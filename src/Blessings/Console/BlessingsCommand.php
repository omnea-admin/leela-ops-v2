<?php

namespace Leela\Ops\Blessings\Console;

use Illuminate\Console\Command;
use Leela\Ops\Blessings\BlessingBatchService;
use Leela\Ops\Blessings\BlessingService;
use Leela\Ops\Blessings\Levels;
use Leela\Support\RecordError;
use Leela\Support\ValidationError;

/**
 * Staff side of the blessings scheme until the console has screens for it:
 *
 *   php artisan leela:blessings import "January run" codes.csv
 *   php artisan leela:blessings status "January run" active        (or retired, draft)
 *   php artisan leela:blessings member +919876543210
 *   php artisan leela:blessings gift +919876543210 spark
 */
final class BlessingsCommand extends Command
{
    protected $signature = 'leela:blessings {action : import, status, member or gift} {subject : print run name, or phone (+91...)} {value? : CSV file, status or level} {--actor=console : who is doing this, for the audit log}';

    protected $description = 'Blessing strips: import and switch on print runs, look up members, record gifts.';

    public function handle(BlessingBatchService $batches, BlessingService $blessings): int
    {
        $actor = (string) $this->option('actor');
        $subject = (string) $this->argument('subject');
        $value = (string) $this->argument('value');
        try {
            switch ($this->argument('action')) {
                case 'import':
                    $batch = $batches->import($actor, $subject, $this->rows($value));
                    $this->info("Imported {$batch['strips']} strips as a draft. They work once the run is active.");
                    break;
                case 'status':
                    $id = $batches->idByName($subject);
                    $batch = $batches->setStatus($actor, $id, $batches->get($id)['version'], $value);
                    $this->info("\"$subject\" is now {$batch['status']} ({$batch['claimed']} of {$batch['strips']} strips claimed).");
                    break;
                case 'member':
                    $member = $blessings->byPhone($subject);
                    $this->info("{$member['phone']}: {$member['points']} blessings");
                    foreach ($member['gifts'] as $gift) {
                        $this->line("  {$gift['level']}: ".Levels::GIFTS[$gift['level']].($gift['given_at'] ? " (given {$gift['given_at']} UTC)" : ' (to give)'));
                    }
                    break;
                case 'gift':
                    $blessings->giveGift($actor, $blessings->byPhone($subject)['id'], $value);
                    $this->info("Recorded: $value gift given to $subject.");
                    break;
                default:
                    $this->error('The action must be import, status, member or gift.');

                    return self::INVALID;
            }
        } catch (RecordError $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return \Generator<array<string, string>> */
    private function rows(string $path): \Generator
    {
        $file = is_file($path) ? fopen($path, 'r') : false;
        if ($file === false) {
            throw new ValidationError("The file \"$path\" cannot be read.", 'file', 'unreadable');
        }
        $header = fgetcsv($file, escape: '') ?: [];
        while (($line = fgetcsv($file, escape: '')) !== false) {
            if ($line !== [null]) {
                yield count($line) === count($header) ? array_combine($header, $line) : [];
            }
        }
        fclose($file);
    }
}
