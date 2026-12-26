<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::whereRaw('lower(email) = ?', [Str::lower($data['email'])])->first();

        // Hash even when the account is unknown so timing does not reveal it.
        $valid = Hash::check($data['password'], $user?->password ?? cache()->rememberForever('login.dummy_hash', fn () => Hash::make(Str::random(32))));
        if (! $user || ! $valid || ! $user->active) {
            ActivityLog::record('login_failed', $user, 'Failed sign-in for '.$data['email']);
            $this->refuse('These details do not match an active account.', 'email');
        }

        if ($user->two_factor_confirmed_at) {
            $request->session()->regenerate();
            $request->session()->put('two_factor', ['user' => $user->id, 'at' => now()->timestamp]);

            return response()->json(['two_factor' => true]);
        }

        return $this->signIn($request, $user);
    }

    public function challenge(Request $request)
    {
        $data = $request->validate(['code' => 'required|string|max:32']);
        $pending = $request->session()->get('two_factor');
        $user = $pending && now()->timestamp - $pending['at'] < 600 ? User::find($pending['user']) : null;
        if (! $user || ! $user->active) {
            $this->refuse('Your sign-in expired. Enter your email and password again.', 'code');
        }
        if (! $this->codeIsValid($user, $data['code'])) {
            ActivityLog::record('login_failed', $user, "Wrong two-factor code for {$user->email}");
            $this->refuse('That code is not valid.', 'code');
        }
        $request->session()->forget('two_factor');

        return $this->signIn($request, $user);
    }

    public function me(Request $request)
    {
        $user = $request->user()->load('role.permissions', 'department', 'consultant:id,user_id,code,availability');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->only('key', 'name'),
            'department' => $user->department?->name,
            'consultant' => $user->consultant?->only('id', 'code', 'availability'),
            'permissions' => $user->permissionKeys(),
            'two_factor_enabled' => (bool) $user->two_factor_confirmed_at,
            'two_factor_required' => (bool) (config('sak.enforce_two_factor') && $user->role?->requires_two_factor),
            'must_set_up_two_factor' => $user->mustSetUpTwoFactor(),
        ];
    }

    public function logout(Request $request)
    {
        ActivityLog::record('logout', $request->user(), "{$request->user()->name} signed out");
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function forgot(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $user = User::where('email', $request->email)->where('active', true)->first();
        if ($user) {
            Password::sendResetLink(['email' => $user->email]);
        }

        return ['message' => 'If that address has an account, a link to set a password is on its way.'];
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'token' => 'required', 'email' => 'required|email',
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            event(new PasswordReset($user));
        });
        if ($status !== Password::PASSWORD_RESET) {
            $this->refuse('This link is invalid or has expired. Request a new one.', 'email');
        }

        return ['message' => 'Your password is set. You can now sign in.'];
    }

    public function twoFactorSetup(Request $request, Google2FA $g2fa)
    {
        $user = $request->user();
        abort_if((bool) $user->two_factor_confirmed_at, 409, 'Two-factor authentication is already on.');
        $secret = $g2fa->generateSecretKey(32);
        $user->forceFill(['two_factor_secret' => $secret])->saveQuietly();

        return ['secret' => $secret, 'url' => $g2fa->getQRCodeUrl('Salons Assured', $user->email, $secret)];
    }

    public function twoFactorConfirm(Request $request, Google2FA $g2fa)
    {
        $data = $request->validate(['code' => 'required|digits:6']);
        $user = $request->user();
        abort_if((bool) $user->two_factor_confirmed_at || ! $user->two_factor_secret, 409, 'Start the setup again.');
        $step = $g2fa->verifyKeyNewer($user->two_factor_secret, $data['code'], 0);
        if ($step === false) {
            $this->refuse('That code is not valid. Check the time on your phone and try again.', 'code');
        }
        $codes = collect(range(1, 8))->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)));
        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => $codes->map(fn ($c) => hash('sha256', $c))->all(),
        ])->saveQuietly();
        ActivityLog::record('two_factor_enabled', $user, "{$user->name} turned on two-factor authentication");

        return ['recovery_codes' => $codes];
    }

    private function signIn(Request $request, User $user)
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        ActivityLog::record('login', $user, "{$user->name} signed in");

        return $this->me($request->setUserResolver(fn () => $user));
    }

    private function codeIsValid(User $user, string $code): bool
    {
        $code = Str::lower(trim($code));
        if (preg_match('/^\d{6}$/', $code)) {
            // Each code works once, so a code seen over a shoulder cannot be replayed.
            $step = (new Google2FA)->verifyKeyNewer($user->two_factor_secret, $code, $user->two_factor_last_step ?? 0);
            if ($step === false) {
                return false;
            }
            $user->forceFill(['two_factor_last_step' => $step])->saveQuietly();

            return true;
        }
        $codes = $user->two_factor_recovery_codes ?? [];
        $hash = hash('sha256', $code);
        if (! in_array($hash, $codes, true)) {
            return false;
        }
        $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($codes, [$hash]))])->saveQuietly();
        ActivityLog::record('recovery_code_used', $user, "{$user->name} used a recovery code");

        return true;
    }
}
