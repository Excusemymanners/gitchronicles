<?php

namespace App\Console\Commands;

use App\Models\RepositoryRequest;
use App\Models\SyncUpload;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Public server: the privacy prune. Requests closed more than 30 days ago are deleted with their requesters' email
 * addresses (the rows of request_subscribers go with them), and uploads that were never finished are deleted with
 * their bytes after two days. Scheduled daily.
 */
#[Signature('public:prune')]
#[Description('Delete requests closed more than 30 days ago (with their email addresses) and abandoned uploads')]
class PublicPrune extends Command
{
    public function handle(): int
    {
        $days = (int) config('gitchronicle.requests.retention_days');

        $requests = RepositoryRequest::whereNotNull('closed_at')->where('closed_at', '<', now()->subDays($days))->delete();

        $uploads = 0;

        foreach (SyncUpload::where('updated_at', '<', now()->subDays(2))->get() as $upload) {
            Storage::disk('local')->deleteDirectory($upload->directory());
            $upload->delete();
            $uploads++;
        }

        $this->components->info("Deleted {$requests} closed request(s) and {$uploads} old upload(s).");

        return self::SUCCESS;
    }
}
