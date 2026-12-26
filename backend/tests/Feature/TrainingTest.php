<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Consultant;
use App\Models\Course;
use App\Models\Enrolment;
use App\Models\SkillMark;
use App\Models\Training;
use App\Models\TrainingLink;
use App\Notifications\TrainingMail;
use App\Services\Learning;
use App\Services\Onboarding;
use App\Services\PersonalData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrainingTest extends TestCase
{
    private function course(array $extra = [], bool $publish = true): array
    {
        $c = $this->postJson('/api/courses', $extra + ['title' => 'Shampooing', 'audience' => 'technical', 'objectives' => 'Every wash feels the same', 'trainer_guide' => 'Private notes for the trainer', 'pass_mark' => 50, 'min_attendance' => 80, 'certificate_months' => 12, 'assignment' => 'Describe your best wash.',
            'topics' => [['name' => 'Water temperature', 'standard' => 'Tests it on the wrist'], ['name' => 'Scalp massage', 'practical' => true]],
            'questions' => [['question' => 'Where do you test the water?', 'options' => ['Wrist', 'Elbow'], 'answer' => 0], ['question' => 'What comes first?', 'options' => ['Massage', 'Consultation'], 'answer' => 1]]])->assertCreated()->json();

        return $publish ? $this->postJson("/api/courses/{$c['id']}/status", ['status' => 'published'])->assertOk()->json() : $c;
    }

    private function training(array $course, ?Client $client, ?Consultant $trainer, int $sessions = 1): Training
    {
        $id = $this->postJson('/api/trainings', ['course_id' => $course['id'], 'title' => 'Shampooing for the team', 'client_id' => $client?->id, 'mode' => 'on_site', 'trainer_id' => $trainer?->id])->assertCreated()->json('id');
        for ($i = $sessions; $i > 0; $i--) {
            $at = now()->subDays($i)->setTime(9, 0);
            $this->postJson("/api/trainings/$id/sessions", ['title' => "Day $i", 'starts_at' => $at, 'ends_at' => $at->copy()->addHours(3), 'topic_ids' => [$course['topics'][0]['id']]])->assertOk();
        }
        $this->postJson("/api/trainings/$id/people", ['people' => [['name' => 'Achieng', 'email' => 'achieng@test.test', 'phone' => '0711000001'], ['name' => 'Barasa']]])->assertOk();

        return Training::findOrFail($id);
    }

    private function register(Training $t, array $status): void
    {
        foreach ($t->sessions()->get() as $s) {
            $this->postJson("/api/trainings/{$t->id}/sessions/{$s->id}/register", ['attendance' => $status, 'taught_ids' => $s->topic_ids])->assertOk();
        }
    }

    private function byLearner(string $token, string $action, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson("/api/public/training/$token/$action", $data);
    }

    public function test_a_course_says_what_is_taught_before_it_is_offered(): void
    {
        Storage::fake('local');
        $this->as('operations');
        $c = $this->course(['objectives' => null], false);
        $this->postJson("/api/courses/{$c['id']}/status", ['status' => 'published'])->assertStatus(422);
        $this->postJson('/api/trainings', ['course_id' => $c['id'], 'title' => 'Too early', 'mode' => 'online'])->assertStatus(422);
        $full = collect($c)->only('title', 'audience', 'pass_mark', 'min_attendance', 'topics', 'questions')->all() + ['objectives' => 'Same every time'];
        $this->putJson("/api/courses/{$c['id']}", ['questions' => [['question' => 'x', 'options' => ['a', 'b'], 'answer' => 2]]] + $full)->assertStatus(422)->assertJsonValidationErrors('questions');
        $this->putJson("/api/courses/{$c['id']}", ['required' => true] + $full)->assertStatus(422)->assertJsonValidationErrors('required');
        $this->putJson("/api/courses/{$c['id']}", ['links' => [['title' => 'Bad', 'url' => 'javascript:alert(1)']]] + $full)->assertStatus(422);

        // Topics keep their identity when renamed and moved.
        $full['topics'] = [['id' => $c['topics'][1]['id'], 'name' => 'Massage'], ['id' => $c['topics'][0]['id'], 'name' => 'Water']];
        $saved = $this->putJson("/api/courses/{$c['id']}", $full)->assertOk()->json();
        $this->assertSame([$c['topics'][1]['id'], $c['topics'][0]['id']], array_column($saved['topics'], 'id'));
        $this->postJson("/api/courses/{$c['id']}/status", ['status' => 'published'])->assertOk();

        $this->post("/api/courses/{$c['id']}/files", ['title' => 'Handout', 'file' => UploadedFile::fake()->create('handout.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('files.0.title', 'Handout');
        $this->as('business_development');
        $this->assertArrayNotHasKey('questions', $this->getJson("/api/courses/{$c['id']}")->assertOk()->json());
        $this->postJson('/api/courses', [])->assertForbidden();
    }

    public function test_a_certificate_needs_attendance_skills_exam_and_assignment(): void
    {
        $this->as('operations');
        $c = $this->course();
        $trainer = $this->activeConsultant();
        $t = $this->training($c, $this->client(), $trainer, 2);
        [$a, $b] = $t->enrolments()->get()->all();
        [$water, $massage] = array_column($c['topics'], 'id');
        $url = "/api/trainings/{$t->id}";

        $this->actingAs($trainer->user()->first());
        $s = $t->sessions()->first();
        $this->postJson("$url/sessions/{$s->id}/register", ['attendance' => [$a->id => 'present']])->assertStatus(422);
        $this->postJson("$url/complete", ['report' => 'x', 'recommendations' => 'y'])->assertStatus(422);
        $this->register($t, [$a->id => 'present', $b->id => 'absent']);
        $this->postJson("$url/marks", ['stage' => 'follow_up', 'marks' => [$a->id => [$water => 3]]])->assertStatus(422);
        $this->postJson("$url/marks", ['stage' => 'before', 'marks' => [$a->id => [$water => 1, $massage => 2]]])->assertOk();
        $this->postJson("$url/marks", ['stage' => 'after', 'marks' => [$a->id => [$water => 4, $massage => 2]]])->assertOk();
        $this->postJson("$url/marks", ['stage' => 'after', 'marks' => [$a->id => [999999 => 4]]])->assertStatus(422);
        $this->postJson("$url/complete", ['report' => 'x', 'recommendations' => 'y'])->assertStatus(422); // the second person is not marked
        $this->postJson("$url/marks", ['stage' => 'after', 'marks' => [$b->id => [$water => 3, $massage => 3]]])->assertOk();
        $this->postJson("$url/complete", ['report' => 'Both topics taught', 'recommendations' => 'Practise the massage'])->assertOk()->assertJsonPath('status', 'completed');
        $this->postJson("$url/certificates")->assertForbidden(); // a trainer does not certify their own class
        $this->postJson("$url/marks", ['stage' => 'after', 'marks' => [$a->id => [$massage => 4]]])->assertStatus(422);
        $this->postJson("$url/marks", ['stage' => 'follow_up', 'marks' => [$a->id => [$massage => 3]]])->assertOk()->assertJsonPath('people.0.before', 1.5)->assertJsonPath('people.0.after', 3);

        $right = collect($c['questions'])->pluck('answer', 'id')->all();
        $this->byLearner($a->token, 'exam', ['answers' => array_slice($right, 0, 1, true)])->assertStatus(422);
        $this->byLearner($a->token, 'exam', ['answers' => $right])->assertOk()->assertJsonPath('score', 100);
        $this->byLearner($a->token, 'exam', ['answers' => $right])->assertStatus(422);
        $manager = $this->user('operations');
        $this->actingAs($manager)->postJson("$url/certificates")->assertStatus(422);
        $this->byLearner($a->token, 'assignment', ['text' => 'I greet the client, then I test the water.'])->assertOk()->assertJsonPath('assignment.status', 'submitted');
        $this->actingAs($trainer->user()->first())->postJson("$url/people/{$a->id}/review", ['decision' => 'redo'])->assertStatus(422);
        $this->postJson("$url/people/{$a->id}/review", ['decision' => 'approved', 'feedback' => 'Well described'])->assertOk();

        $this->actingAs($manager)->postJson("$url/certificates")->assertOk()->assertJsonPath('people.0.ready', true)->assertJsonPath('people.1.certified_at', null);
        $a->refresh();
        $this->assertSame(today()->addMonthsNoOverflow(12)->toDateString(), $a->certificate_expires_on->toDateString());
        $this->assertStringStartsWith('%PDF', $this->get("/api/public/training/{$a->token}/certificate")->assertOk()->getContent());
        $this->get("/api/public/training/{$b->token}/certificate")->assertNotFound();
    }

    public function test_an_exam_has_three_tries_and_never_gives_its_answers_away(): void
    {
        $this->as('operations');
        $c = $this->course(['pass_mark' => 60]);
        $t = $this->training($c, null, null);
        $e = $t->enrolments()->first();
        $wrong = collect($c['questions'])->mapWithKeys(fn ($q) => [$q['id'] => 0])->all(); // one of two right: 50%
        $page = $this->getJson("/api/public/training/{$e->token}")->assertOk();
        $this->assertStringNotContainsString('"answer"', $page->getContent());
        $this->assertStringNotContainsString('Private notes', $page->getContent());
        $this->assertStringNotContainsString('Barasa', $page->getContent());
        $this->assertNull($e->refresh()->opened_at); // staff looking is not the learner looking
        $this->actingAs($this->user('operations'), 'web')->postJson("/api/public/training/{$e->token}/exam", ['answers' => $wrong])->assertStatus(422);
        $this->assertSame(0, $e->attempts()->count());
        for ($i = 0; $i < 3; $i++) {
            $this->byLearner($e->token, 'exam', ['answers' => $wrong])->assertOk()->assertJsonPath('exam.tries_left', 2 - $i);
        }
        $this->byLearner($e->token, 'exam', ['answers' => $wrong])->assertStatus(422);
        $this->getJson("/api/public/training/{$e->token}")->assertJsonPath('exam.questions', null);
        $this->as('operations');
        $this->postJson("/api/trainings/{$t->id}/people/{$e->id}/retry")->assertOk();
        $this->postJson("/api/trainings/{$t->id}/people/{$e->id}/retry")->assertStatus(422);
        $this->byLearner($e->token, 'exam', ['answers' => $wrong])->assertOk();
    }

    public function test_consultants_reach_only_their_own_classes_and_learning(): void
    {
        $this->as('operations');
        $c = $this->course();
        $mine = $this->activeConsultant();
        $other = $this->activeConsultant();
        $t = $this->training($c, $this->client(), $mine);
        $this->postJson("/api/trainings/{$t->id}/people", ['consultant_ids' => [$other->id, $mine->id]])->assertOk();
        $study = $t->enrolments()->where('consultant_id', $other->id)->sole();
        $this->assertSame(0, $t->enrolments()->where('consultant_id', $mine->id)->count()); // nobody certifies themselves

        $this->actingAs($other->user()->first());
        $this->getJson("/api/trainings/{$t->id}")->assertNotFound();
        $this->getJson('/api/trainings')->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/api/courses/{$c['id']}")->assertNotFound();
        $this->getJson('/api/my-learning')->assertOk()->assertJsonCount(1);
        $this->getJson("/api/my-learning/{$study->id}")->assertOk()->assertJsonPath('kind', 'learner');
        $this->getJson('/api/training-consultants')->assertForbidden();

        $this->actingAs($mine->user()->first());
        $this->getJson("/api/my-learning/{$study->id}")->assertNotFound();
        $page = $this->getJson("/api/trainings/{$t->id}")->assertOk()->assertJsonPath('course.trainer_guide', 'Private notes for the trainer');
        $this->assertStringNotContainsString($study->token, $page->getContent());
        $this->postJson("/api/trainings/{$t->id}/people", ['people' => [['name' => 'X']]])->assertForbidden();
        $this->as('finance');
        $this->getJson('/api/trainings')->assertForbidden();
    }

    public function test_required_courses_finish_the_standards_step_of_a_consultant(): void
    {
        $this->as('operations');
        $c = $this->course(['title' => 'Ethics', 'audience' => 'consultants', 'required' => true, 'assignment' => null]);
        $consultant = Consultant::create(['name' => 'New Person', 'email' => 'new@test.test', 'status' => 'approved']);
        app(Onboarding::class)->start($consultant);
        $consultant->onboardingSteps()->where('position', '<', $consultant->onboardingSteps()->where('key', 'orientation')->value('position'))->update(['completed_at' => now()]);
        $this->postJson("/api/consultants/{$consultant->id}/steps/orientation")->assertStatus(422);

        $this->postJson('/api/training-consultants', ['course_id' => $c['id'], 'consultant_ids' => [$consultant->id]])->assertOk()->assertJsonPath('added', 1);
        $this->postJson('/api/training-consultants', ['course_id' => $c['id'], 'consultant_ids' => [$consultant->id]])->assertOk()->assertJsonPath('added', 0);
        $this->getJson('/api/training-consultants')->assertOk()->assertJsonPath('people.0.missing.0.title', 'Ethics');
        $e = Enrolment::where('consultant_id', $consultant->id)->sole();
        $this->byLearner($e->token, 'exam', ['answers' => collect($c['questions'])->pluck('answer', 'id')->all()])->assertOk();
        $this->assertNotNull($e->refresh()->certified_at);
        $this->assertNotNull($consultant->onboardingSteps()->where('key', 'orientation')->value('completed_at'));

        // It runs out, so the consultant is missing it again and may take it once more.
        $e->update(['certificate_expires_on' => today()->subDay()]);
        $this->as('operations');
        $this->getJson('/api/training-consultants')->assertJsonCount(1, 'people.0.missing');
        $this->postJson('/api/training-consultants', ['course_id' => $c['id'], 'consultant_ids' => [$consultant->id]])->assertJsonPath('added', 1);
    }

    public function test_the_owner_follows_the_class_and_says_who_applies_it(): void
    {
        Notification::fake();
        $this->as('operations');
        $client = $this->client();
        $contact = $client->contacts()->create(['name' => 'Owner', 'email' => 'owner@test.test', 'is_primary' => true]);
        $stranger = $this->client('Other')->contacts()->create(['name' => 'Stranger', 'email' => 's@test.test']);
        $t = $this->training($this->course(), $client, null);
        $e = $t->enrolments()->first();
        $this->postJson("/api/trainings/{$t->id}/links", ['client_contact_id' => $stranger->id, 'email' => false])->assertStatus(422);
        $this->postJson("/api/trainings/{$t->id}/links", ['client_contact_id' => $contact->id, 'email' => true])->assertOk();
        $this->app->terminate();
        Notification::assertSentOnDemand(TrainingMail::class);
        $link = TrainingLink::sole();
        $this->assertSame('sent', $link->email_status);

        $this->actingAs($this->user('operations'), 'web')->postJson("/api/public/training/{$link->token}/people/{$e->id}/check", ['applying' => 5])->assertStatus(422);
        $this->byLearner($link->token, "people/{$e->id}/check", ['applying' => 6])->assertStatus(422);
        $page = $this->byLearner($link->token, "people/{$e->id}/check", ['applying' => 2, 'note' => 'Forgets the wrist test'])->assertOk()->assertJsonPath('kind', 'owner')->assertJsonPath('people.0.check.applying', 2);
        $this->assertStringNotContainsString('0711000001', $page->getContent());
        $this->byLearner($link->token, 'exam', ['answers' => [1 => 0]])->assertNotFound();
        $this->byLearner($e->token, "people/{$e->id}/check", ['applying' => 5])->assertNotFound();
        $this->as('operations');
        $this->getJson("/api/trainings/{$t->id}")->assertJsonPath('people.0.checks.0.by', 'Owner');
        $this->travel(400)->days();
        $this->getJson("/api/public/training/{$link->token}")->assertNotFound();
    }

    public function test_a_learner_can_be_exported_and_erased(): void
    {
        $this->as('operations');
        $c = $this->course();
        $t = $this->training($c, $this->client(), null);
        [$a, $b] = $t->enrolments()->get()->all();
        $this->register($t, [$a->id => 'late', $b->id => 'present']);
        $this->postJson("/api/trainings/{$t->id}/marks", ['stage' => 'after', 'marks' => [$a->id => [$c['topics'][0]['id'] => 3]]])->assertOk();
        $people = app(PersonalData::class);
        $this->assertSame(['enrolment'], array_column($people->search('achieng'), 'type'));
        $this->assertContains('Training attendance', array_column($people->export($a), 'title'));
        $people->erase($a, 'Asked for it');
        $this->getJson("/api/public/training/{$a->token}")->assertNotFound();
        $this->assertSame(1, SkillMark::count());
        $this->assertDatabaseMissing('enrolments', ['phone' => '0711000001']);
        $this->assertFalse(DB::table('activity_logs')->where('description', 'like', '%Achieng%')->exists());

        $x = $this->activeConsultant();
        $this->postJson("/api/trainings/{$t->id}/people", ['consultant_ids' => [$x->id]])->assertOk();
        $this->assertNotNull($people->blocker(Enrolment::where('consultant_id', $x->id)->sole()));
        $people->erase($x, 'Asked for it');
        $this->assertSame(PersonalData::ERASED, Enrolment::where('consultant_id', $x->id)->value('name'));
    }

    public function test_reminders_and_clashes(): void
    {
        $this->as('operations');
        $boss = $this->user('operations');
        $trainer = $this->activeConsultant();
        $c = $this->course();
        $t = $this->training($c, $this->client(), $trainer, 2);
        $two = $this->training($c, null, null);
        $s = $two->sessions()->first();
        $this->putJson("/api/trainings/{$two->id}", ['course_id' => $c['id'], 'title' => 'Second', 'mode' => 'online', 'trainer_id' => $trainer->id])->assertOk();
        $this->putJson("/api/trainings/{$two->id}/sessions/{$s->id}", ['title' => 'Clash', 'starts_at' => $s->starts_at, 'ends_at' => $s->ends_at])->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $this->travel(2)->days();
        $this->assertSame(2, app(Learning::class)->remind());
        $this->assertSame(0, app(Learning::class)->remind());
        $this->assertSame(2, DB::table('alerts')->where('user_id', $trainer->user_id)->count());
        $this->actingAs($boss)->getJson('/api/alerts')->assertOk()->assertJsonPath('data.0.about', 'Training');
    }
}
