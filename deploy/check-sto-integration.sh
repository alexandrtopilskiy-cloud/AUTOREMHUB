#!/usr/bin/env bash
# Read-only preflight. Run as the API service user from a deployed release.
set -u
cd "$(dirname "$0")/../api" || exit 1
fail=0
if php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$ok = true;
foreach (["bootstrap_token" => strlen((string) config("sto_integration.bootstrap_token")) >= 43, "app_key" => (bool) config("app.key")] as $name => $valid) {
 echo ($valid ? "PASS " : "FAIL ").$name.PHP_EOL; $ok = $ok && $valid;
}
try { App\Services\StoIntegrationApiClient::baseUrl(); echo "PASS peer_url\n"; } catch (Throwable $e) { echo "FAIL peer_url\n"; $ok = false; }
echo config("sto_integration.revocation_worker") ? "WARN worker enabled\n" : "PASS worker disabled\n";
try {
 foreach (["sto_integrations","sto_revocation_outbox"] as $table) {
  $exists = Illuminate\Support\Facades\Schema::hasTable($table);
  echo ($exists ? "PASS " : "FAIL ").$table.PHP_EOL; $ok = $ok && $exists;
 }
} catch (Throwable $e) { echo "FAIL database check\n"; $ok = false; }
exit($ok ? 0 : 1);
' 2>/dev/null; then :; else echo "FAIL API preflight"; fail=1; fi
if php artisan schedule:list >/dev/null 2>&1; then echo "PASS scheduler configuration readable"; else echo "FAIL scheduler configuration"; fail=1; fi
echo "WARN verify actual cron execution, TLS, backups and proxy limits separately"
exit "$fail"
