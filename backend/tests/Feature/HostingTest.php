<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Services\DirectUploads;
use App\Support\AfterReply;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** What changes when the system runs on a host such as Vercel. */
class HostingTest extends TestCase
{
    private function online(): void
    {
        config(['sak.files_disk' => 's3']);
        Storage::fake('s3');
        Storage::disk('s3')->buildTemporaryUploadUrlsUsing(fn ($path) => ['url' => "https://storage.test/$path", 'headers' => []]);
    }

    private function send(string $name, string $bytes): string
    {
        $u = $this->postJson('/api/uploads', ['name' => $name, 'type' => 'application/pdf', 'size' => strlen($bytes)])->assertOk()->json('upload');
        Storage::disk('s3')->put(substr($u['url'], strlen('https://storage.test/')), $bytes);

        return $u['ticket'];
    }

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

    public function test_a_server_with_its_own_disk_takes_files_with_the_form(): void
    {
        $this->as('operations');
        $this->postJson('/api/uploads', ['name' => 'a.pdf', 'type' => 'application/pdf', 'size' => 9_000_000])->assertOk()->assertExactJson(['upload' => null]);
    }

    public function test_a_large_file_goes_through_storage_and_is_checked_like_any_other(): void
    {
        $this->online();
        $this->as('operations');
        $form = fn (string $ticket, string $field = 'file') => $this->post('/api/documents', ['title' => 'Plan', 'category' => 'other', 'direct' => [['field' => $field, 'ticket' => $ticket]]], ['Accept' => 'application/json']);
        $id = $form($ticket = $this->send('Plan of work.pdf', self::PDF))->assertCreated()->json('id');
        $v = Document::findOrFail($id)->latestVersion;
        $this->assertSame(['Plan of work.pdf', 'application/pdf', strlen(self::PDF), hash('sha256', self::PDF)], [$v->original_name, $v->mime, (int) $v->size, $v->sha256]);
        $this->assertSame([$v->path], Storage::disk('s3')->allFiles());
        $this->assertSame(self::PDF, $this->get("/api/documents/$id/download")->assertOk()->streamedContent());

        $form($ticket)->assertJsonValidationErrors('file'); // used once
        $form('made up')->assertJsonValidationErrors('file');
        $form($this->send('virus.pdf', "MZ\x90\x00 this is a program"))->assertJsonValidationErrors('file');
        $form($this->send('a.pdf', self::PDF), 'file/../x')->assertUnprocessable();
        config(['sak.upload_max_kb' => 1]);
        $big = $this->postJson('/api/uploads', ['name' => 'b.pdf', 'type' => 'application/pdf', 'size' => 2000]);
        $big->assertJsonValidationErrors('size');
        $form($this->sendUnderstated())->assertJsonValidationErrors('file');
        $this->assertSame(1, Document::count());
    }

    /** Says that the file is small and then sends a large one. */
    private function sendUnderstated(): string
    {
        $u = $this->postJson('/api/uploads', ['name' => 'b.pdf', 'type' => 'application/pdf', 'size' => 10])->json('upload');
        Storage::disk('s3')->put(substr($u['url'], strlen('https://storage.test/')), self::PDF.str_repeat(' ', 5000));

        return $u['ticket'];
    }

    public function test_a_ticket_belongs_to_the_person_who_asked_for_it(): void
    {
        $this->online();
        $this->as('operations');
        $ticket = $this->send('a.pdf', self::PDF);
        $this->as('management');
        $this->post('/api/documents', ['title' => 'Plan', 'category' => 'other', 'direct' => [['field' => 'file', 'ticket' => $ticket]]], ['Accept' => 'application/json'])->assertJsonValidationErrors('file');
    }

    public function test_unused_files_are_removed_after_a_day(): void
    {
        $this->online();
        Storage::disk('s3')->put('incoming/old', 'x');
        Storage::disk('s3')->put('documents/2026/12/kept', 'x');
        $this->assertSame(0, app(DirectUploads::class)->clean());
        $this->travel(25)->hours();
        $this->assertSame(1, app(DirectUploads::class)->clean());
        Storage::disk('s3')->assertExists('documents/2026/12/kept');
    }

    public function test_the_timer_runs_what_is_due_once_and_needs_its_secret(): void
    {
        $secret = str_repeat('s', 32);
        $this->getJson('/api/cron', ['Authorization' => 'Bearer '])->assertNotFound();
        config(['sak.cron_secret' => $secret]);
        $this->getJson('/api/cron')->assertNotFound();
        $this->getJson('/api/cron', ['Authorization' => 'Bearer wrong'])->assertNotFound();
        $call = fn () => $this->getJson('/api/cron', ['Authorization' => "Bearer $secret"])->assertOk()->json('ran');

        $this->travelTo('2026-12-28 05:02:00'); // 08:02 or 05:02 in Nairobi makes no difference to the first call
        $first = $call();
        $this->assertArrayHasKey('sak:watch', $first);
        $this->assertArrayHasKey('sak:reports', $first);
        $this->assertNotContains('failed', $first);
        $this->assertSame([], $call());
        $this->travel(5)->minutes();
        $this->assertSame(['sak:watch'], array_keys($call()));
        $this->travel(1)->days(); // calls that the host skipped are caught up
        $this->assertArrayHasKey('sak:reports', $call());
        Cache::lock('timetable', 60)->get();
        $this->travel(1)->minutes();
        $this->assertSame([], $call());
    }

    public function test_work_is_done_before_the_answer_where_the_host_stops_early(): void
    {
        $log = [];
        AfterReply::run(function () use (&$log) { $log[] = 'later'; });
        $this->assertSame([], $log);
        config(['sak.work_before_reply' => true]);
        DB::transaction(function () use (&$log) {
            AfterReply::run(function () use (&$log) { $log[] = 'saved'; });
            $this->assertSame([], $log);
        });
        $this->assertSame(['saved'], $log);
        AfterReply::run(fn () => throw new \RuntimeException('mail server is down')); // reported, not shown to the person
    }
}
