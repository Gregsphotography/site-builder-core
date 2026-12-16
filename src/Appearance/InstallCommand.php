<?php

declare(strict_types=1);

namespace SiteBuilder\Core\Appearance;

use DateTimeImmutable;
use Illuminate\Console\Command;
use SiteBuilder\Core\Installation\MigrationPublisher;

final class InstallCommand extends Command
{
    protected $signature = 'site-builder:appearance-install';

    protected $description = 'Publish optional site appearance and site-part migrations without running them';

    public function handle(MigrationPublisher $migrations): int
    {
        $time = new DateTimeImmutable;
        $history = $migrations->publish(__DIR__.'/../../database/history-migrations', database_path('migrations'), $time);
        $parts = $migrations->publish(__DIR__.'/../../database/site-parts-migrations', database_path('migrations'), $time->modify('+1 second'));
        $appearance = $migrations->publish(__DIR__.'/../../database/appearance-migrations', database_path('migrations'), $time->modify('+2 seconds'));
        $this->components->info((count($history) + count($parts) + count($appearance)).' appearance and prerequisite migration(s) published. Run php artisan migrate explicitly.');

        return self::SUCCESS;
    }
}
