<?php

namespace App\Console\Commands;

use App\Models\Service;
use App\Services\CountryAvailabilityService;
use Illuminate\Console\Command;

/**
 * Pre-warms the per-service storefront country lists.
 *
 * forService() rebuilds through a live provider call (up to the
 * provider timeout). Cache::flexible's stale-while-revalidate only
 * defers that rebuild when the runtime honours post-response
 * callbacks — on hosts where it doesn't, the first customer after
 * the fresh window waits on the provider synchronously. Running
 * this every few minutes from the scheduler keeps every entry in
 * its fresh window, so the expensive rebuild always happens here
 * in cron, never in a customer request.
 *
 * Entries inside the stale window are served instantly and their
 * rebuild is deferred to command termination; entries past the
 * stale window rebuild synchronously inside this command. Either
 * way the provider call is paid once per service per cycle at
 * most — fresh entries cost nothing.
 */
class WarmServiceCountries extends Command
{
    protected $signature = 'catalog:warm';
    protected $description = 'Pre-warm storefront service→country availability caches';

    public function handle(CountryAvailabilityService $availability): int
    {
        $services = Service::customerEnabled()->get();
        $warmed = 0;
        $failed = 0;

        foreach ($services as $service) {
            try {
                $started = microtime(true);
                $data = $availability->forService($service);
                $ms = (int) ((microtime(true) - $started) * 1000);
                $this->line(sprintf('%s: %d countries (%dms)', $service->slug, $data['count'], $ms));
                $warmed++;
            } catch (\Throwable $e) {
                // A single service/provider failure must not stop the
                // rest — the stale cache keeps serving meanwhile.
                $failed++;
                $this->warn("{$service->slug}: {$e->getMessage()}");
            }
        }

        $this->info("Warmed {$warmed} service(s)" . ($failed ? ", {$failed} failed" : ''));

        return self::SUCCESS;
    }
}
