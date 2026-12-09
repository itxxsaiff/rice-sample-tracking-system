<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\PhotoStorage;
use App\Support\ReferenceNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Removes all business records entered while testing, so the live system can
 * start clean. Keeps: admin accounts and rice varieties (and the AI spending
 * log, so the monthly limit stays correct). Numbering restarts: samples from
 * SAMPLE_NUMBER_START, dispatches from DSP-0001, trucks from LD-0001.
 *
 * Shows what will be removed and only runs after typing CLEAR.
 * Take a database backup first.
 */
class ClearTestData extends Command
{
    protected $signature = 'app:clear-test-data
        {--keep-users : Keep every user account, not only admins}';

    protected $description = 'Delete all samples, dispatches, trucks, mills, buyers and history (keeps admins and rice varieties)';

    /** Deleted in this order (children before parents). */
    private const TABLES = [
        'ai_audit_logs', 'ai_actions', 'ai_messages', 'ai_conversations',
        'loading_photos', 'loadings', 'sample_dispatches', 'samples', 'sample_bundles',
        'mills', 'buyers', 'activities', 'sync_operations', 'reference_sequences',
    ];

    private const LABELS = [
        'samples' => 'Samples', 'sample_dispatches' => 'Dispatch lines', 'loadings' => 'Truck loadings',
        'loading_photos' => 'Truck photos', 'mills' => 'Rice mills', 'buyers' => 'Buyers',
        'activities' => 'History entries', 'ai_conversations' => 'AI chats', 'sync_operations' => 'Phone sync records',
    ];

    public function handle(): int
    {
        $removeUsers = $this->option('keep-users')
            ? collect()
            : User::query()->where('role', '!=', UserRole::Admin->value)->orderBy('name')->get(['id', 'name', 'email']);
        $admins = User::query()->where('role', UserRole::Admin->value)->orderBy('name')->get(['id', 'name', 'email']);

        if ($admins->isEmpty()) {
            $this->error('There is no admin account. Nothing was changed.');

            return self::FAILURE;
        }

        $this->warn('This permanently deletes the following from '.config('database.connections.'.config('database.default').'.database').':');
        $this->table(['Will be deleted', 'Count'], collect(self::LABELS)->map(fn ($label, $table) => [$label, number_format(DB::table($table)->count())])->values()->all());
        if ($removeUsers->isNotEmpty()) {
            $this->line('User accounts that will be removed (not admins):');
            $removeUsers->each(fn ($u) => $this->line("  - {$u->name} <{$u->email}>"));
        }
        $this->info('Kept: '.$admins->count().' admin account(s) ('.$admins->pluck('email')->join(', ').'), '
            .DB::table('rice_varieties')->count().' rice varieties'.($this->option('keep-users') ? ', all other users' : '').', AI spending log.');

        if ($this->ask('Type CLEAR to delete all of this (anything else cancels)') !== 'CLEAR') {
            $this->line('Cancelled. Nothing was changed.');

            return self::SUCCESS;
        }

        // Photo files are removed only after the database change has committed.
        $files = DB::table('loading_photos')->pluck('path')->merge(DB::table('samples')->whereNotNull('photo_path')->pluck('photo_path'));

        DB::transaction(function () use ($removeUsers) {
            foreach (self::TABLES as $table) {
                DB::table($table)->delete();
            }
            if ($removeUsers->isNotEmpty()) {
                DB::table('sessions')->whereIn('user_id', $removeUsers->pluck('id'))->delete();
                DB::table('password_reset_tokens')->whereIn('email', $removeUsers->pluck('email'))->delete();
                DB::table('users')->whereIn('id', $removeUsers->pluck('id'))->delete();
            }
        });

        $files->each(fn ($path) => rescue(fn () => PhotoStorage::delete($path), report: false));
        $this->resetIds();

        $this->info('Done. All test records are deleted.');
        $this->line('Next sample number: '.ReferenceNumber::peek('sample').' · next dispatch: '.ReferenceNumber::peek('dispatch').' · next truck: '.ReferenceNumber::peek('loading'));
        $this->line('Phones drop the old records by themselves the next time they are online.');

        return self::SUCCESS;
    }

    /** Record ids (seen in page addresses) start from 1 again on MySQL. */
    private function resetIds(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        foreach (self::TABLES as $table) {
            if ($table !== 'reference_sequences') {
                rescue(fn () => DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = 1"), report: false);
            }
        }
    }
}
