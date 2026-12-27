<?php

use Darvis\Printserver\Models\PrintJob;
use Darvis\Printserver\Services\PrintQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config(['printserver.administration' => 'amsterdam']);
    $this->withHeaders(['Authorization' => 'Bearer token-amsterdam']);
    $this->queue = app(PrintQueue::class);
});

test('without timeouts a job waits forever, as before', function () {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');

    $this->travel(3)->days();

    expect($this->queue->expire())->toBe(0);
    $this->postJson('print/claim')->assertJsonPath('jobs.0.uuid', $job->uuid);
});

test('a job no box fetched in time fails and is not handed out when the box comes back', function () {
    config(['printserver.pending_timeout' => 10]);
    $old = $this->queue->queue('PRINTER01', 'old');

    $this->travel(11)->minutes();
    $new = $this->queue->queue('PRINTER01', 'new');

    $this->postJson('print/claim')
        ->assertJsonCount(1, 'jobs')
        ->assertJsonPath('jobs.0.uuid', $new->uuid);

    expect($old->refresh()->status)->toBe(PrintJob::STATUS_FAILED)
        ->and($old->error)->toBe('No print box fetched this job within 10 minute(s).')
        ->and($old->contents())->toBe('old');
});

test('an application can expire jobs itself, because a box that is off never claims', function () {
    config(['printserver.pending_timeout' => 10]);
    $job = $this->queue->queue('PRINTER01', 'pdfdata');

    $this->travel(11)->minutes();

    expect($this->queue->expire())->toBe(1)
        ->and($job->refresh()->status)->toBe(PrintJob::STATUS_FAILED);
});

test('a claimed job without a report becomes unknown and its file is no longer served', function () {
    config(['printserver.claimed_timeout' => 5]);
    $job = $this->queue->queue('PRINTER01', 'pdfdata');
    $this->postJson('print/claim')->assertJsonCount(1, 'jobs');

    $this->travel(6)->minutes();
    $this->postJson('print/claim')->assertJsonCount(0, 'jobs');

    expect($job->refresh()->status)->toBe(PrintJob::STATUS_UNKNOWN);
    $this->get('print/file/'.$job->uuid)->assertStatus(410);
});

test('a late report still settles an unknown job', function () {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');
    $job->update(['error' => 'late', 'status' => PrintJob::STATUS_UNKNOWN]);

    $this->postJson('print/done/'.$job->uuid)->assertJsonPath('status', 'printed');

    expect($job->refresh()->status)->toBe(PrintJob::STATUS_PRINTED)
        ->and($job->error)->toBeNull();
});

test('a box can report that it does not know whether a job was printed', function () {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');

    $this->postJson('print/failed/'.$job->uuid, ['error' => 'not finished in time', 'unknown' => true])
        ->assertJsonPath('status', 'unknown');

    expect($job->refresh()->status)->toBe(PrintJob::STATUS_UNKNOWN)
        ->and($job->error)->toBe('not finished in time');
    $this->postJson('print/claim')->assertJsonCount(0, 'jobs');
});

test('a printed job never becomes failed, because then somebody prints it again', function () {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');
    $this->postJson('print/done/'.$job->uuid)->assertOk();

    $this->postJson('print/failed/'.$job->uuid, ['error' => 'timeout'])->assertJsonPath('status', 'printed');

    expect($job->refresh()->status)->toBe(PrintJob::STATUS_PRINTED);
});

test('a failed or unknown job can be printed again once, as a new job', function (string $status) {
    $job = $this->queue->queue('ZEBRA01', 'labeldata', 'Label 1', 'zpl');
    $job->update(['status' => $status]);

    $new = $this->queue->reprint($job);

    expect($new->uuid)->not->toBe($job->uuid)
        ->and($new->only(['administration', 'format', 'printer', 'status', 'title']))->toBe([
            'administration' => 'amsterdam',
            'format' => 'zpl',
            'printer' => 'ZEBRA01',
            'status' => 'pending',
            'title' => 'Label 1',
        ])
        ->and($new->contents())->toBe('labeldata')
        ->and($job->refresh()->status)->toBe($status)
        ->and(fn () => $this->queue->reprint($job))->toThrow(LogicException::class, 'is gone');
})->with([PrintJob::STATUS_FAILED, PrintJob::STATUS_UNKNOWN]);

test('a report of done that arrives during a failed report wins', function () {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');

    // Marks the job printed right after failed() has read it.
    $raced = false;
    PrintJob::retrieved(function (PrintJob $read) use (&$raced) {
        if (! $raced) {
            $raced = true;
            PrintJob::whereKey($read->getKey())->update(['status' => PrintJob::STATUS_PRINTED]);
        }
    });

    $this->postJson('print/failed/'.$job->uuid, ['error' => 'timeout'])->assertJsonPath('status', 'printed');
    expect($job->refresh()->status)->toBe(PrintJob::STATUS_PRINTED);
});

test('a reprint that is rolled back keeps the file with the old job', function () {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');
    $job->update(['status' => PrintJob::STATUS_FAILED]);

    DB::beginTransaction();
    $this->queue->reprint($job);
    DB::rollBack();

    expect($job->refresh()->contents())->toBe('pdfdata')
        ->and(PrintJob::count())->toBe(1);
});

test('a job that may still come out cannot be printed again', function (string $status) {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');
    $job->update(['status' => $status]);

    expect(fn () => $this->queue->reprint($job))->toThrow(LogicException::class, 'this one is '.$status);
})->with([PrintJob::STATUS_CLAIMED, PrintJob::STATUS_PENDING, PrintJob::STATUS_PRINTED]);

test('somebody who saw the sheet settles an unknown job, and its file is dropped', function () {
    $job = $this->queue->queue('PRINTER01', 'pdfdata');
    $job->update(['status' => PrintJob::STATUS_UNKNOWN]);

    $job->markPrinted();

    expect($job->refresh()->status)->toBe(PrintJob::STATUS_PRINTED);
    Storage::disk('local')->assertMissing($job->path);
});

test('a claim remembers when the box was last seen', function () {
    expect($this->queue->lastSeen('amsterdam'))->toBeNull();

    $this->freezeSecond();
    $this->postJson('print/claim')->assertOk();

    expect($this->queue->lastSeen('amsterdam')?->getTimestamp())->toBe(now()->getTimestamp())
        ->and($this->queue->lastSeen('rotterdam'))->toBeNull();
});

test('a test page takes a size in millimetres', function () {
    $content = (string) $this->queue->queueTestPage('label-packing', size: '100x150mm')->contents();

    expect($content)->toContain('/MediaBox [0 0 283.46 425.20]')
        ->and($content)->toContain('(Size: 100x150mm) Tj');
});
