<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Console;

use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\CaptureKeys;
use DewaldHugo\Sunset\Capture\CaptureTable;
use DewaldHugo\Sunset\Exceptions\CaptureException;
use Illuminate\Console\Command;

/**
 * Deletes every capture that belongs to one user.
 *
 * A capture belongs to a user when it was made while that user was signed in (or when `capture.subject.resolver`
 * named them), and subject attribution was on. Captures are linked to a user by a keyed hash, so this command
 * hashes the id you give it with the current capture key and with every previous key, and deletes the matches.
 * Captures that were made without a user, or with attribution off, cannot be found this way.
 */
class ForgetCommand extends Command
{
    private const BATCH = 1000;

    protected $signature = 'sunset:forget
        {userId : The id of the user, as the resolver returns it}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete every capture that belongs to one user';

    public function handle(): int
    {
        $table = $this->laravel->make(CaptureTable::class);

        if (! $table->exists()) {
            $this->components->error('The "'.CapturedRequest::TABLE.'" table does not exist, so there is nothing to delete.');

            return self::FAILURE;
        }

        try {
            $hashes = $this->laravel->make(CaptureKeys::class)->allSubjectHashes((string) $this->argument('userId'));
        } catch (CaptureException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $connection = $table->connection();
        $count = $connection->table(CapturedRequest::TABLE)->whereIn('subject_hash', $hashes)->count();

        if ($count === 0) {
            $this->components->info('No captures belong to this user.');

            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->components->error("{$count} capture(s) would be deleted. Add --force to delete without being asked.");

                return self::FAILURE;
            }

            if (! $this->confirm("Delete {$count} capture(s) that belong to user {$this->argument('userId')}? This cannot be undone.")) {
                $this->line('Nothing was deleted.');

                return self::FAILURE;
            }
        }

        $deleted = 0;

        do {
            $ids = $connection->table(CapturedRequest::TABLE)->whereIn('subject_hash', $hashes)->limit(self::BATCH)->pluck('id')->all();

            if ($ids !== []) {
                $deleted += $connection->table(CapturedRequest::TABLE)->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === self::BATCH);

        $this->components->info("Deleted {$deleted} capture(s).");
        $this->line('Captures that were made with subject attribution turned off, or while nobody was signed in, have no subject and are not covered. Usage counts hold no user data.');

        return self::SUCCESS;
    }
}
