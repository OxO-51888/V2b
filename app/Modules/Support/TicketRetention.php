<?php

namespace App\Modules\Support;

use DirectoryIterator;
use Illuminate\Support\Facades\DB;

class TicketRetention
{
    public const KEEP_DAYS = 30;
    public const BATCH_SIZE = 100;

    public function prune(): array
    {
        $cutoff = $this->cutoff();
        $upperId = (int) DB::table('v2_ticket')->max('id');
        $cursor = $scanned = $tickets = $messages = $imageErrors = 0;
        while ($cursor < $upperId) {
            $rows = DB::table('v2_ticket')->where('id', '>', $cursor)->where('id', '<=', $upperId)
                ->orderBy('id')->limit(self::BATCH_SIZE)->get(['id', 'status', 'updated_at']);
            if ($rows->isEmpty()) break;
            foreach ($rows as $row) {
                if ((int) $row->status !== 1 || !$row->updated_at || $row->updated_at <= 0 || $row->updated_at >= $cutoff) continue;
                $deleted = DB::transaction(function () use ($row, $cutoff) {
                    // The same parent-row lock serializes replies, edits, and retention.
                    $ticket = DB::table('v2_ticket')->where('id', $row->id)->lockForUpdate()->first(['id', 'status', 'updated_at']);
                    if (!$ticket || (int) $ticket->status !== 1 || !$ticket->updated_at
                        || $ticket->updated_at <= 0 || $ticket->updated_at >= $cutoff) return null;
                    $recent = DB::table('v2_ticket_message')->where('ticket_id', $ticket->id)
                        ->where(function ($query) use ($cutoff) {
                            foreach (['created_at', 'updated_at', 'edited_at', 'deleted_at'] as $field) $query->orWhere($field, '>=', $cutoff);
                        })->exists();
                    if ($recent) return null;
                    $count = DB::table('v2_ticket_message')->where('ticket_id', $ticket->id)->delete();
                    DB::table('v2_ticket')->where('id', $ticket->id)->delete();
                    return $count;
                }, 1);
                if ($deleted !== null) {
                    $tickets++;
                    $messages += $deleted;
                    if (!$this->removeImages((int) $row->id)) $imageErrors++;
                }
            }
            $scanned += $rows->count();
            $cursor = (int) $rows->last()->id;
            if ($cursor < $upperId) $this->pause();
        }
        // A prior crash after the DB commit must not leave private images forever.
        $orphanErrors = $this->pruneOrphanImages();
        return compact('cutoff', 'scanned', 'tickets', 'messages', 'imageErrors', 'orphanErrors');
    }

    protected function cutoff(): int
    {
        return time() - self::KEEP_DAYS * 86400;
    }

    protected function pause(): void
    {
        usleep(100000);
    }

    protected function imageRoot(): string
    {
        return storage_path('app/ticket-images');
    }

    protected function removeImages(int $ticketId): bool
    {
        $base = $this->imageRoot();
        if (is_link($base)) return false;
        if (!file_exists($base)) return true;
        $root = realpath($base);
        if (!$root || !is_dir($root)) return false;
        $directory = $root . DIRECTORY_SEPARATOR . $ticketId;
        if (is_link($directory)) return false;
        if (!file_exists($directory)) return true;
        if (!is_dir($directory) || realpath($directory) !== $directory) return false;
        $ok = true;
        try {
            foreach (new DirectoryIterator($directory) as $entry) {
                if ($entry->isDot()) continue;
                if ($entry->isLink() || !$entry->isFile() || !preg_match('/\A[a-f0-9]{32}\z/D', $entry->getFilename())) {
                    $ok = false;
                    continue;
                }
                if (!@unlink($entry->getPathname())) $ok = false;
            }
            return $ok && @rmdir($directory);
        } catch (\UnexpectedValueException $error) {
            return false;
        }
    }

    private function pruneOrphanImages(): int
    {
        $root = $this->imageRoot();
        if (is_link($root)) return 1;
        if (!file_exists($root)) return 0;
        if (!is_dir($root) || !is_readable($root)) return 1;
        $ids = [];
        $errors = 0;
        foreach (new DirectoryIterator($root) as $entry) {
            $name = $entry->getFilename();
            if (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $name)) continue;
            $ids[] = (int) $name;
            if (count($ids) >= self::BATCH_SIZE) {
                $errors += $this->removeOrphans($ids);
                $ids = [];
                $this->pause();
            }
        }
        if ($ids) $errors += $this->removeOrphans($ids);
        return $errors;
    }

    private function removeOrphans(array $ids): int
    {
        $existing = DB::table('v2_ticket')->whereIn('id', $ids)->pluck('id')->all();
        $errors = 0;
        foreach (array_diff($ids, $existing) as $id) if (!$this->removeImages($id)) $errors++;
        return $errors;
    }
}
