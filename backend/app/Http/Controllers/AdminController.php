<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\AssessmentQuestion;
use App\Models\BusinessTier;
use App\Models\Department;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceCategory;
use App\Models\Specialisation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    private const LISTS = ['service-categories' => ServiceCategory::class, 'specialisations' => Specialisation::class, 'departments' => Department::class];

    /** Choices for dropdowns. People's names are only sent to staff. */
    public function lookups(Request $request)
    {
        $staff = $request->user()->can('projects.view_all');

        return [
            'service_categories' => ServiceCategory::where('active', true)->orderBy('id')->get(['id', 'name']),
            'specialisations' => Specialisation::where('active', true)->orderBy('name')->get(['id', 'name']),
            'departments' => $staff ? Department::where('active', true)->orderBy('name')->get(['id', 'name']) : [],
            'tiers' => $staff ? BusinessTier::where('active', true)->orderByDesc('min_score')->get(['id', 'name']) : [],
            'staff' => $staff ? User::where('active', true)->whereHas('role', fn ($r) => $r->where('key', '!=', 'consultant'))
                ->orderBy('name')->get(['id', 'name']) : [],
        ];
    }

    public function users(Request $request)
    {
        $q = User::with('role:id,key,name', 'department:id,name', 'manager');

        return $this->page($request, $this->search($q, $request->search, ['name', 'email'])->orderBy('name'));
    }

    public function storeUser(Request $request)
    {
        $user = User::create($this->userRules($request) + ['password' => Str::random(40)]);
        Password::sendResetLink(['email' => $user->email]);

        return response()->json($user->load('role:id,key,name', 'department:id,name', 'manager'), 201);
    }

    public function updateUser(Request $request, User $user)
    {
        $data = $this->userRules($request, $user);
        $superId = Role::where('key', 'super_admin')->value('id');
        $losesAdmin = $user->role_id === $superId && ((int) $data['role_id'] !== $superId || ! $data['active']);
        if ($losesAdmin && User::where('role_id', $superId)->where('active', true)->whereKeyNot($user->id)->doesntExist()) {
            $this->refuse('This is the last active super administrator, so it must stay active in that role.');
        }
        $user->update($data);

        return $user->load('role:id,key,name', 'department:id,name', 'manager');
    }

    public function sendPasswordLink(User $user)
    {
        Password::sendResetLink(['email' => $user->email]);

        return ['message' => "A link to set a password was sent to {$user->email}."];
    }

    public function resetTwoFactor(Request $request, User $user)
    {
        if ($user->is($request->user())) {
            $this->refuse('Ask another administrator to reset your own two-factor authentication.');
        }
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->saveQuietly();
        ActivityLog::record('two_factor_reset', $user, "Two-factor authentication reset for {$user->name}");

        return $user->load('role:id,key,name', 'department:id,name', 'manager');
    }

    public function roles()
    {
        return ['roles' => Role::with('permissions:id,key')->withCount('users')->orderBy('id')->get(), 'permissions' => Permission::orderBy('id')->get(['id', 'key', 'name', 'group'])];
    }

    public function updateRole(Request $request, Role $role)
    {
        if ($role->key === 'super_admin') {
            $this->refuse('The super administrator role always has every permission.');
        }
        $data = $request->validate(['requires_two_factor' => 'required|boolean', 'permission_ids' => 'present|array', 'permission_ids.*' => 'exists:permissions,id']);
        $before = $role->permissions()->pluck('key');
        $role->update(['requires_two_factor' => $data['requires_two_factor']]);
        $role->permissions()->sync($data['permission_ids']);
        $after = $role->permissions()->pluck('key');
        ActivityLog::record('permissions_changed', $role, "Permissions changed for {$role->name}",
            ['added' => $after->diff($before)->values(), 'removed' => $before->diff($after)->values()]);

        return $this->roles();
    }

    public function list(string $list)
    {
        return $this->model($list)::orderBy('name')->get();
    }

    public function saveListItem(Request $request, string $list, ?int $id = null)
    {
        $class = $this->model($list);
        $row = $id ? $class::findOrFail($id) : new $class;
        $row->fill($request->validate(['name' => ['required', 'string', 'max:255', Rule::unique($row->getTable())->ignore($id)], 'active' => 'required|boolean']))->save();

        return $this->list($list);
    }

    public function questions()
    {
        return AssessmentQuestion::orderBy('position')->orderBy('id')->get();
    }

    public function saveQuestion(Request $request, ?int $id = null)
    {
        $data = $request->validate([
            'category' => 'required|in:people,systems,growth,client_experience', 'area' => 'required|string|max:255', 'prompt' => 'required|string|max:500',
            'recommendation' => 'required|string|max:500', 'weight' => 'required|integer|between:1,3', 'active' => 'required|boolean',
        ]);
        $id ? AssessmentQuestion::findOrFail($id)->update($data)
            : AssessmentQuestion::create($data + ['position' => (int) AssessmentQuestion::max('position') + 1]);

        return $this->questions();
    }

    public function audit(Request $request)
    {
        $q = ActivityLog::with('user')
            ->when($request->action, fn ($q, $v) => $q->where('action', $v))
            ->when($request->user_id, fn ($q, $v) => $q->where('user_id', $v))
            ->when($request->from, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($request->to, fn ($q, $v) => $q->whereDate('created_at', '<=', $v));

        return $this->page($request, $this->search($q, $request->search, ['description'])->latest('id'));
    }

    private function model(string $list): string
    {
        return self::LISTS[$list] ?? abort(404);
    }

    private function userRules(Request $request, ?User $user = null): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:255', 'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user)], 'reports_to' => 'nullable|integer|exists:users,id',
            'phone' => 'nullable|string|max:30', 'role_id' => 'required|exists:roles,id', 'department_id' => 'nullable|exists:departments,id', 'active' => 'required|boolean',
        ]);
        // Walk up from the new manager: meeting this person again would make a circle.
        for ($next = $data['reports_to'] ?? null, $seen = []; $user && $next && ! isset($seen[$next]); $next = User::withTrashed()->whereKey($next)->value('reports_to')) {
            if ((int) $next === $user->id) {
                $this->refuse('This person cannot report to themselves or to someone below them.', 'reports_to');
            }
            $seen[$next] = true;
        }

        return $data;
    }
}
