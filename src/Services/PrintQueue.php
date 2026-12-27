<?php

namespace Darvis\Printserver\Services;

use Darvis\Printserver\Models\PrintJob;
use Darvis\Printserver\Support\PrintserverConfig;
use Darvis\Printserver\Support\TestPage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;

/**
 * Queues print jobs for the boxes on location and cleans them up again. This is
 * the only place where a job is created.
 */
class PrintQueue
{
    private const LAST_SEEN = 'printserver:last-seen:';

    /**
     * Queues one job for a printer.
     *
     * @param  string  $printer  The key of the printer: a key of printserver.printers, or the name of the printer on the box
     * @param  string  $content  Raw content: a PDF, or the bytes for a label printer
     * @param  string|null  $title  Description shown in the log of the box
     * @param  string  $format  pdf or zpl
     */
    public function queue(string $printer, string $content, ?string $title = null, string $format = 'pdf'): PrintJob
    {
        return $this->store(
            PrintserverConfig::printerOnBox($printer),
            PrintserverConfig::printerAdministration($printer),
            $content,
            $title,
            $format,
        );
    }

    /**
     * Prints a failed or unknown job again, as a new job with the same content.
     *
     * The old job stays as history but its file goes to the new one, so it can be reprinted
     * once and a double click never gives two sheets. Only the rows change, in one
     * transaction, so the file is never lost halfway.
     *
     * @throws LogicException When the job is not failed or unknown, or its file is gone
     */
    public function reprint(PrintJob $job): PrintJob
    {
        return DB::transaction(function () use ($job) {
            $job = PrintJob::whereKey($job->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($job->status, [PrintJob::STATUS_FAILED, PrintJob::STATUS_UNKNOWN], true)) {
                throw new LogicException('Only a failed or unknown print job can be printed again, this one is '.$job->status.'.');
            }

            if ($job->contents() === null) {
                throw new LogicException('The file of this print job is gone, queue the document again.');
            }

            $path = $job->path;
            $job->update(['path' => '']);

            return $this->create((string) Str::uuid(), $path, $job->printer, $job->administration, $job->title, $job->format);
        });
    }

    /**
     * Gives jobs that waited too long their final status, following pending_timeout and
     * claimed_timeout. Every claim does this; call it before you show a status as well,
     * because a box that is off never claims.
     *
     * @return int The number of jobs that changed
     */
    public function expire(): int
    {
        $changed = 0;

        // The status is part of the update itself, so a job that a box claims or reports at
        // this very moment keeps what the box made of it.
        if (($minutes = PrintserverConfig::pendingTimeout()) !== null) {
            $changed += PrintJob::where('status', PrintJob::STATUS_PENDING)
                ->where('created_at', '<', now()->subMinutes($minutes))
                ->update([
                    'error' => 'No print box fetched this job within '.$minutes.' minute(s).',
                    'status' => PrintJob::STATUS_FAILED,
                ]);
        }

        if (($minutes = PrintserverConfig::claimedTimeout()) !== null) {
            $changed += PrintJob::where('status', PrintJob::STATUS_CLAIMED)
                ->where('claimed_at', '<', now()->subMinutes($minutes))
                ->update([
                    'error' => 'The print box did not report back within '.$minutes.' minute(s).',
                    'status' => PrintJob::STATUS_UNKNOWN,
                ]);
        }

        return $changed;
    }

    /**
     * When a box last asked for work, or null when it never did. Kept in the cache.
     *
     * @param  string  $box  The name of the box, as in its token
     */
    public function lastSeen(string $box): ?Carbon
    {
        $timestamp = Cache::get(self::LAST_SEEN.$box);

        return $timestamp === null ? null : Carbon::createFromTimestamp((int) $timestamp, config('app.timezone'));
    }

    /**
     * Remembers that a box asked for work.
     */
    public function markSeen(string $box): void
    {
        Cache::forever(self::LAST_SEEN.$box, now()->getTimestamp());
    }

    /**
     * Writes the content to the disk and the row to the table.
     */
    private function store(string $printer, ?string $administration, string $content, ?string $title, string $format): PrintJob
    {
        $uuid = (string) Str::uuid();
        $path = PrintserverConfig::path().'/'.$uuid.'.'.$format;

        Storage::disk(PrintserverConfig::disk())->put($path, $content);

        return $this->create($uuid, $path, $printer, $administration, $title, $format);
    }

    private function create(string $uuid, string $path, string $printer, ?string $administration, ?string $title, string $format): PrintJob
    {
        return PrintJob::create([
            'administration' => $administration,
            'format' => $format,
            'path' => $path,
            'printer' => $printer,
            'status' => PrintJob::STATUS_PENDING,
            'title' => $title,
            'uuid' => $uuid,
        ]);
    }

    /**
     * Queues a test page in the paper or label size of the printer.
     *
     * Without a text the page names the printer, its size, the administration and the
     * time, so a sheet that comes out tells you where it was meant to go.
     *
     * @param  string|null  $size  A key of TestPage::SIZES or millimetres such as 100x150mm; null takes the size from the config
     */
    public function queueTestPage(string $printer, ?string $text = null, ?string $size = null): PrintJob
    {
        $size ??= PrintserverConfig::printerSize($printer);
        $name = PrintserverConfig::printers()[$printer] ?? $printer;

        $text ??= implode("\n", [
            'Test page',
            $name === $printer ? $printer : $printer.': '.$name,
            'Size: '.($size === 'a4' ? 'A4' : (str_ends_with($size, 'mm') ? $size : $size.' inch')),
            'Administration: '.(PrintserverConfig::printerAdministration($printer) ?? 'none'),
            now()->format('d-m-Y H:i:s'),
        ]);

        return $this->queue($printer, TestPage::pdf($text, $size), 'Test page '.$printer);
    }

    /**
     * Removes jobs and their files older than the given number of days.
     *
     * @return int The number of jobs removed
     */
    public function cleanup(?int $days = null): int
    {
        $days = $days === null ? PrintserverConfig::keepDays() : max(1, $days);
        $jobs = PrintJob::where('created_at', '<', now()->subDays($days))->get();

        foreach ($jobs as $job) {
            $job->forgetFile();
            $job->delete();
        }

        return $jobs->count();
    }

    /**
     * The administration of this installation, or null when there is only one.
     */
    public function administration(): ?string
    {
        return PrintserverConfig::administration();
    }
}
