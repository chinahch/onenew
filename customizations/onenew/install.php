<?php
// Apply the small, source-controlled overlay to the exact upstream image.
// Copyright and license files are deliberately retained with the base image.
declare(strict_types=1);

$root = $argv[1] ?? '/www';
$custom = __DIR__;
function replaceOnce(string $path, string $old, string $new): void
{
    $source = file_get_contents($path);
    if ($source !== false) { $source = str_replace("\r\n", "\n", $source); }
    if ($source === false || substr_count($source, $old) !== 1) {
        throw new RuntimeException('Pinned upstream anchor changed: ' . basename($path));
    }
    if (file_put_contents($path, str_replace($old, $new, $source)) === false) {
        throw new RuntimeException('Cannot write overlay target');
    }
}
function copyOverlay(string $source, string $target): void
{
    if (!is_dir($source)) {
        throw new RuntimeException('Missing overlay source: ' . $source);
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile() || $file->isLink()) {
            throw new RuntimeException('Only regular overlay files are supported');
        }
        $destination = $target . DIRECTORY_SEPARATOR . substr($file->getPathname(), strlen($source) + 1);
        if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0755, true)) {
            throw new RuntimeException('Cannot create overlay directory');
        }
        if (!copy($file->getPathname(), $destination)) {
            throw new RuntimeException('Cannot copy overlay file');
        }
    }
}

copyOverlay($custom . '/health/app', $root . '/app');
copyOverlay($custom . '/user-portal/backend/app', $root . '/app');
copyOverlay($custom . '/runtime/app', $root . '/app');
require $custom . '/runtime/install-subscription-tokens.php';
applyOnenewSubscriptionTokens($root);
require $custom . '/domains/install.php';
applyOnenewUserDomains($root);
copyOverlay($custom . '/migration/app', $root . '/app');
copyOverlay($custom . '/web-restore/app', $root . '/app');
copyOverlay($custom . '/cloud-backup/app', $root . '/app');
require $custom . '/cloud-backup/install.php';
applyOnenewCloudBackup($root);
copyOverlay($custom . '/energy/app', $root . '/app');
copyOverlay($custom . '/bandwidth/app', $root . '/app');
require $custom . '/bandwidth/install.php';
applyOnenewNodeBandwidth($root);
require $custom . '/runtime/install-ids.php';
applyOnenewResourceIds($root);
copyOverlay($custom . '/external/app', $root . '/app');
require $custom . '/external/install.php';
applyOnenewExternalNodes($root);
copyOverlay($custom . '/egress/app', $root . '/app');
replaceOnce($root . '/app/Services/ServerService.php',
    "        return \$response;\n    }",
    "        \$ipFamily = \\App\\Onenew\\MachineEgress::forNode(\$node);\n        if (\$ipFamily !== null) \$response['ip_family'] = \$ipFamily;\n        return \$response;\n    }");
copyOverlay($custom . '/traffic/app', $root . '/app');
copyOverlay($custom . '/protocols/app', $root . '/app');
require $custom . '/protocols/install.php';
applyOnenewProtocolPatch($root);
require $custom . '/protocols/fragment-install.php';
applyOnenewFragmentPatch($root);
require $custom . '/protocols/clash-xhttp-alpn-install.php';
applyOnenewClashXhttpAlpnPatch($root);
require $custom . '/protocols/utls-install.php';
applyOnenewUtlsFingerprintPatch($root);
$rulesDir = $root . '/resources/rules';
if (is_dir($rulesDir)) {
    if (is_file($rulesDir . '/default.clash.yaml') && !is_file($rulesDir . '/custom.stash.yaml')) {
        if (!copy($rulesDir . '/default.clash.yaml', $rulesDir . '/custom.stash.yaml')) {
            throw new RuntimeException('Cannot preserve default stash rule template');
        }
    }
    $clashTemplate = $custom . '/protocols/rules/default.clashmeta.yaml';
    foreach (['custom.clashmeta.yaml', 'custom.clash.yaml'] as $targetRuleFile) {
        if (!copy($clashTemplate, $rulesDir . '/' . $targetRuleFile)) {
            throw new RuntimeException('Cannot install default Clash template: ' . $targetRuleFile);
        }
    }
}
copyOverlay($custom . '/exit-probe/app', $root . '/app');
copyOverlay($custom . '/remote-upgrade/app', $root . '/app');
copyOverlay($custom . '/cloudflared/app', $root . '/app');
copyOverlay($custom . '/self-steal/app', $root . '/app');
copyOverlay($custom . '/telegram-ops/app', $root . '/app');
copyOverlay($custom . '/ai-operations/app', $root . '/app');
copyOverlay($custom . '/runtime-logs/app', $root . '/app');
copyOverlay($custom . '/yamabiko/app', $root . '/app');
require $custom . '/yamabiko/install.php';
applyOnenewYamabikoWs($root);
copyOverlay($custom . '/landing-library/app', $root . '/app');
require $custom . '/landing-library/install.php';
applyOnenewLandingLibrary($root);
require $custom . '/ss-transport/install.php';
applyOnenewShadowsocksTransport($root);
replaceOnce($root . '/app/Services/ServerService.php',
    "            'kernel_status' => (bool) (\$metrics['kernel_status'] ?? false),",
    "            'kernel_status' => (bool) (\$metrics['kernel_status'] ?? false),\n"
    . "            'kernel_type' => in_array(\$metrics['kernel_type'] ?? null, ['xray', 'singbox'], true) ? \$metrics['kernel_type'] : null,\n"
    . "            'onenew_runtime' => (\$metrics['onenew_runtime'] ?? null) === true,");
$serverServicePath = $root . '/app/Services/ServerService.php';
$serverServiceSrc = str_replace("\r\n", "\n", file_get_contents($serverServicePath));
$realityNeedle = "2 => \$protocolSettings['reality_settings'],";
$realityUpdated = str_replace($realityNeedle, "2 => \\App\\Onenew\\SelfSteal\\SelfStealService::applyRealityDest(\$protocolSettings['reality_settings']),", $serverServiceSrc, $realityCount);
if ($realityCount !== 2) {
    throw new RuntimeException('Pinned ServerService reality_settings anchor changed (expected 2, got ' . $realityCount . ')');
}
file_put_contents($serverServicePath, $realityUpdated);
replaceOnce($root . '/app/Services/ServerService.php',
    "            'networkSettings' => data_get(\$protocolSettings, 'network_settings') ?: null,",
    "            'networkSettings' => \\App\\Onenew\\SelfSteal\\SelfStealService::normalizeWsNetworkSettings(data_get(\$protocolSettings, 'network'), data_get(\$protocolSettings, 'network_settings') ?: null),");
replaceOnce($root . '/app/Protocols/SingBox.php',
    "            'ws' => [\n                'type' => 'ws',\n                'path' => data_get(\$protocol_settings, 'network_settings.path'),\n                'headers' => (\$host = data_get(\$protocol_settings, 'network_settings.headers.Host')) ? ['Host' => \$host] : null,\n                'max_early_data' => 0,\n                // 'early_data_header_name' => 'Sec-WebSocket-Protocol'\n            ],",
    "            'ws' => \\App\\Onenew\\SelfSteal\\SelfStealService::buildSingBoxWsTransport(\$protocol_settings),");
replaceOnce($root . '/app/Http/Requests/Admin/ServerSave.php',
    "        'reality_settings.short_id' => 'nullable|string',",
    "        'reality_settings.short_id' => 'nullable|string',\n        'reality_settings.self_steal' => 'nullable|boolean',");
replaceOnce($root . '/app/Models/Server.php',
    "                'short_id' => ['type' => 'string', 'default' => null],\n                'allow_insecure' => ['type' => 'boolean', 'default' => false],",
    "                'short_id' => ['type' => 'string', 'default' => null],\n                'allow_insecure' => ['type' => 'boolean', 'default' => false],\n                'self_steal' => ['type' => 'boolean', 'default' => false],");
replaceOnce($root . '/app/Observers/ServerObserver.php', "            'server_port',", "            'host',\n            'server_port',");
// The native controller previously pointed at cedar2025's stock installer.
$machineController = $root . '/app/Http/Controllers/V2/Admin/Server/MachineController.php';
$machineSource = file_get_contents($machineController);
$machineSource = str_replace("\r\n", "\n", $machineSource);
$startCommand = strpos($machineSource, "        \$installerUrl = 'https://raw.githubusercontent.com/cedar2025/xboard-node/dev/install.sh';");
$endCommand = $startCommand === false ? false : strpos($machineSource, "\n        );", $startCommand);
if ($startCommand === false || $endCommand === false) {
    throw new RuntimeException('Pinned machine installer anchor changed');
}
$machineSource = substr($machineSource, 0, $startCommand)
    . '        return \\App\\Onenew\\NodeInstallCommand::make($panelUrl, $machine->token, (int) $machine->id);'
    . substr($machineSource, $endCommand + strlen("\n        );"));
$machineSource = str_replace(
    "            'command' => \$this->buildInstallCommand(\$request, \$machine),",
    "            'command' => \$this->buildInstallCommand(\$request, \$machine),\n"
        . "            'upgrade_command' => \\App\\Onenew\\NodeInstallCommand::upgrade("
        . "rtrim((string) (admin_setting('app_url') ?: \$request->getSchemeAndHttpHost()), '/'), (int) \$machine->id, \$machine->token),",
    $machineSource,
    $upgradeCount
);
if ($upgradeCount !== 1) {
    throw new RuntimeException('Pinned machine upgrade command anchor changed');
}
file_put_contents($machineController, $machineSource);
replaceOnce($machineController, "                    'last_seen_at' => \$machine->last_seen_at,",
    "                    'last_seen_at' => \$machine->last_seen_at,\n                    'connection_status' => \\App\\Onenew\\MachineConnectionStatus::forMachine(\$machine, now()->timestamp),\n                    'tunnel_installed' => \\App\\Onenew\\Cloudflared\\TunnelService::isInstalledForMachine(\$machine),\n                    'self_steal_installed' => \\App\\Onenew\\SelfSteal\\SelfStealService::summaryForMachine(\$machine)['installed'],\n                    'self_steal_domain' => \\App\\Onenew\\SelfSteal\\SelfStealService::summaryForMachine(\$machine)['domain'],\n                    'self_steal_port' => \\App\\Onenew\\SelfSteal\\SelfStealService::summaryForMachine(\$machine)['port'],");
require $custom . '/traffic/install.php';
applyOnenewTrafficPatch($root);
replaceOnce($root . '/app/Console/Kernel.php',
    'app(PluginManager::class)->registerPluginSchedules($schedule);',
    'app(PluginManager::class)->registerPluginSchedules($schedule);' . "\n        \$schedule->command('onenew:prune-telemetry')->dailyAt('02:00')->timezone('Asia/Shanghai')->withoutOverlapping();\n        \$schedule->command('onenew:prune-migrations')->everyTenMinutes()->withoutOverlapping();\n        \$schedule->command('onenew:prune-ai-tasks')->everyTenMinutes()->withoutOverlapping();\n        \$schedule->command('onenew:prune-runtime-logs')->dailyAt('02:00')->timezone('Asia/Shanghai')->withoutOverlapping();\n        \$schedule->command('onenew:prune-ephemeral-logs')->dailyAt('02:30')->timezone('Asia/Shanghai')->withoutOverlapping();\n        \$schedule->command('onenew:check-health-alerts')->everyMinute()->withoutOverlapping();");
replaceOnce($root . '/app/Http/Controllers/V1/Guest/TelegramController.php',
    "        \$this->formatMessage(\$data);",
    "        if (isset(\$data['callback_query']) && is_array(\$data['callback_query'])) {\n            if (\\App\\Onenew\\TelegramOps\\TelegramOpsService::handleCallbackQuery(\$data['callback_query'])) {\n                return;\n            }\n        }\n        \$this->formatMessage(\$data);");
replaceOnce($root . '/app/Http/Controllers/V1/Guest/TelegramController.php',
    "            \$handled = HookManager::filter('telegram.message.handle', false, [\$msg]);",
    "            if (\\App\\Onenew\\TelegramOps\\TelegramOpsService::handleCommand(false, [\$msg])) {\n                return;\n            }\n            \$handled = HookManager::filter('telegram.message.handle', false, [\$msg]);");
replaceOnce($root . '/app/Services/TelegramService.php',
    "            \$commands = HookManager::filter('telegram.bot.commands', []);",
    "            \$commands = \\App\\Onenew\\TelegramOps\\TelegramOpsService::registerCommands(HookManager::filter('telegram.bot.commands', []));");
foreach (['XboardInstall.php', 'XboardUpdate.php'] as $command) {
    replaceOnce($root . '/app/Console/Commands/' . $command,
        'PluginManager::installDefaultPlugins();',
        'PluginManager::installDefaultPlugins();' . "\n        \\App\\Onenew\\OnenewPlugins::installMissing();");
}
// Only a fresh native installation reaches this point in the command. Existing
// deployments keep their administrator-selected registration and brand policy.
replaceOnce($root . '/app/Console/Commands/XboardInstall.php',
    "            \$this->info('正在安装默认插件...');",
    "            \\App\\Models\\Setting::createOrUpdate('invite_force', 1);\n            \\App\\Models\\Setting::createOrUpdate('app_name', '暖秋');\n            \$this->info('正在安装默认插件...');");
replaceOnce($root . '/config/app.php',
    'App\\Providers\\ProtocolServiceProvider::class,',
    'App\\Providers\\ProtocolServiceProvider::class,' . "\n        App\\Onenew\\OnenewServiceProvider::class,");
replaceOnce($root . '/app/Models/Server.php', "class Server extends Model\n{",
    "class Server extends Model\n{\n    use \\App\\Onenew\\NodeHealthAttribute;");

// Keep the existing secure admin URL and subscription routes. Replace only
// the user homepage with the maintained Vue user centre.
$web = $root . '/routes/web.php';
$source = file_get_contents($web);
$start = strpos($source, "Route::get('/', function (Request \$request) {");
$end = strpos($source, "Route::get('/' . admin_setting('secure_path'");
if ($start === false || $end === false || $end <= $start) {
    throw new RuntimeException('Pinned homepage route anchor changed');
}
$homepage = <<<'PHP'
Route::get('/', function () {
    return response()->file(public_path('onenew-user/index.html'), [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
        'Referrer-Policy' => 'same-origin',
    ]);
});

PHP;
file_put_contents($web, str_replace("admin_setting('app_name', 'XBoard')", "admin_setting('app_name', '暖秋')", substr($source, 0, $start) . $homepage . substr($source, $end)));
replaceOnce($web, "    return view('admin', [", "    return response()->view('admin', [");
replaceOnce($web, "    ]);\n});\n\nRoute::get('/' . (admin_setting('subscribe_path', 's'))",
    "    ])->header('Cache-Control', 'no-store');\n});\n\nRoute::get('/' . (admin_setting('subscribe_path', 's'))");
replaceOnce($root . '/app/Http/Middleware/TrustProxies.php',
    "        \"127.0.0.0/8\",\n    ];",
    "        \"127.0.0.0/8\",\n"
    . "        \"2400:cb00::/32\",\n"
    . "        \"2606:4700::/32\",\n"
    . "        \"2803:f800::/32\",\n"
    . "        \"2405:b500::/32\",\n"
    . "        \"2405:8100::/32\",\n"
    . "        \"2a06:98c0::/29\",\n"
    . "        \"2c0f:f248::/32\",\n"
    . "    ];");
replaceOnce($root . '/app/Models/User.php',
    "        'is_staff' => 'boolean',",
    "        'is_staff' => 'boolean',\n        'onenew_no_traffic_reset' => 'boolean',");
replaceOnce($root . '/app/Models/User.php',
    "        return \$this->isActive() &&\n               \$this->next_reset_at !== null &&\n               \$this->next_reset_at <= time();",
    "        return !\$this->onenew_no_traffic_reset &&\n               \$this->isActive() &&\n               \$this->next_reset_at !== null &&\n               \$this->next_reset_at <= time();");
replaceOnce($root . '/app/Services/TrafficResetService.php',
    "  public function calculateNextResetTime(User \$user): ?Carbon\n  {",
    "  public function calculateNextResetTime(User \$user): ?Carbon\n  {\n    if (\$user->onenew_no_traffic_reset) {\n      return null;\n    }");
replaceOnce($root . '/app/Services/TrafficResetService.php',
    "        \$this->recordResetLog(\$user, [",
    "        \\App\\Models\\StatUser::where('user_id', \$user->id)->delete();\n"
    . "        if (\\Illuminate\\Support\\Facades\\Schema::hasTable('v2_onenew_user_node_traffic')) {\n"
    . "            DB::table('v2_onenew_user_node_traffic')->where('user_id', \$user->id)->delete();\n"
    . "        }\n\n"
    . "        \$this->recordResetLog(\$user, [");
replaceOnce($root . '/app/Http/Requests/Admin/UserUpdate.php',
    "            'device_limit' => 'nullable|integer'",
    "            'device_limit' => 'nullable|integer',\n            'onenew_no_traffic_reset' => 'nullable|boolean'");
replaceOnce($root . '/app/Http/Controllers/V2/Admin/UserController.php',
    "        // 处理邀请用户\n"
    . "        if (\$request->input('invite_user_email') && \$inviteUser = User::byEmail(\$request->input('invite_user_email'))->first()) {\n"
    . "            \$params['invite_user_id'] = \$inviteUser->id;\n"
    . "        } else {\n"
    . "            \$params['invite_user_id'] = null;\n"
    . "        }",
    "        // 处理邀请用户（未传字段则保留原值；传空字符串表示明确解绑；无效邮箱返回错误）\n"
    . "        if (\$request->exists('invite_user_email')) {\n"
    . "            \$inviteEmail = trim((string) \$request->input('invite_user_email', ''));\n"
    . "            if (\$inviteEmail === '') {\n"
    . "                \$params['invite_user_id'] = null;\n"
    . "            } else {\n"
    . "                \$inviteUser = User::byEmail(\$inviteEmail)->first();\n"
    . "                if (!\$inviteUser) {\n"
    . "                    return \$this->fail([422, '邀请人邮箱不存在']);\n"
    . "                }\n"
    . "                if ((int) \$inviteUser->id === (int) \$user->id) {\n"
    . "                    return \$this->fail([422, '不能将用户自己设为邀请人']);\n"
    . "                }\n"
    . "                \$params['invite_user_id'] = \$inviteUser->id;\n"
    . "            }\n"
    . "        }");
replaceOnce($root . '/app/Http/Controllers/V2/Admin/UserController.php',
    "        \$params = HookManager::filter('admin.user.update.params', \$params, \$request, \$user);",
    "        \$params = HookManager::filter('admin.user.update.params', \$params, \$request, \$user);\n"
    . "        if (array_key_exists('onenew_no_traffic_reset', \$params)) {\n"
    . "            \$disabled = (bool) \$params['onenew_no_traffic_reset'];\n"
    . "            \$params['onenew_no_traffic_reset'] = \$disabled;\n"
    . "            if (\$disabled) {\n"
    . "                \$params['next_reset_at'] = null;\n"
    . "            } else {\n"
    . "                \$probe = clone \$user;\n"
    . "                \$probe->fill(\$params);\n"
    . "                \$probe->onenew_no_traffic_reset = false;\n"
    . "                \$next = app(\\App\\Services\\TrafficResetService::class)->calculateNextResetTime(\$probe);\n"
    . "                \$params['next_reset_at'] = \$next?->timestamp;\n"
    . "            }\n"
    . "        }");

// Rename runtime commands and worker process labels without changing model
// identities, DB tables, protocol names, or third-party copyright notices.
foreach (['app', 'config'] as $folder) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') { continue; }
        $text = file_get_contents($file->getPathname());
        $next = str_replace(['xboard:', 'xboard-ws-server'], ['onenew:', 'onenew-ws'], $text);
        $next = str_replace(["admin_setting('app_name', 'XBoard')", "admin_setting('app_name', 'Xboard')"], "admin_setting('app_name', '暖秋')", $next);
        if ($file->getFilename() === 'horizon.php') { $next = str_replace("'Xboard' =>", "'onenew' =>", $next); }
        if ($next !== $text) { file_put_contents($file->getPathname(), $next); }
    }
}
$env = $root . '/.env.example';
file_put_contents($env, str_replace(['APP_NAME=XBoard', 'DB_DATABASE=xboard'], ['APP_NAME=onenew', 'DB_DATABASE=onenew'], file_get_contents($env)));
$entrypoint = '/entrypoint.sh';
if ($root !== '/www') { $entrypoint = $root . '/entrypoint.sh'; }
$entry = file_get_contents($entrypoint);
$entry = str_replace(['xboard:', 'xboard-ws-server'], ['onenew:', 'onenew-ws'], $entry);
$entry = str_replace('chown redis:redis /data 2>/dev/null || true',
    'chown redis:www /data && chmod 0750 /data', $entry);
$entry = str_replace("set -e\n", "set -e\nphp /opt/onenew/web-restore/agent.php --recover\n", $entry);
$entry = str_replace('exec "$@"', 'if [ ! -e /www/plugins/SubscriptionGuard ]; then php /opt/onenew/seed-plugins.php /www; fi' . "\n" . 'exec "$@"', $entry);
// A single wrapper preserves the entrypoint's temporary fallback environment for
// BOTH seed and Artisan. A shell "seed && artisan" only scoped it to seed.
$updateCommand='php /www/artisan onenew:update --no-interaction';
if(substr_count($entry,$updateCommand)!==2)throw new RuntimeException('Pinned startup update anchors changed');
$entry = str_replace($updateCommand,'php /opt/onenew/startup-update.php /www',$entry);
file_put_contents($entrypoint, $entry);

$supervisor = $root === '/www' ? '/etc/supervisor/conf.d/supervisord.conf' : $root . '/supervisord.conf';
$text = file_get_contents($supervisor);
foreach (['octane' => 'web', 'horizon' => 'queue', 'redis' => 'cache', 'ws-server' => 'ws', 'caddy' => 'proxy'] as $old => $new) {
    $text = str_replace('[program:' . $old . ']', '[program:onenew-' . $new . ']', $text);
}
$text .= "\n[program:onenew-scheduler]\ncommand=php /www/artisan schedule:work\nautostart=true\nautorestart=true\nuser=www\nredirect_stderr=true\nstdout_logfile=/dev/stdout\nstdout_logfile_maxbytes=0\nstopasgroup=true\nkillasgroup=true\npriority=600\n";
$text .= "\n[unix_http_server]\nfile=/run/onenew-supervisor.sock\nchmod=0700\n[rpcinterface:supervisor]\nsupervisor.rpcinterface_factory=supervisor.rpcinterface:make_main_rpcinterface\n[supervisorctl]\nserverurl=unix:///run/onenew-supervisor.sock\n[program:onenew-restore]\ncommand=php /opt/onenew/web-restore/agent.php\nautostart=true\nautorestart=true\nuser=root\nredirect_stderr=true\nstdout_logfile=/dev/stdout\nstdout_logfile_maxbytes=0\nstopasgroup=true\nkillasgroup=true\npriority=700\n";
file_put_contents($supervisor, $text);
foreach ([$root . '/public/favicon.svg', $root . '/public/assets/admin/favicon.svg'] as $faviconTarget) {
    if (!is_dir(dirname($faviconTarget)) && !mkdir(dirname($faviconTarget), 0755, true)) {
        throw new RuntimeException('Cannot create favicon directory');
    }
    if (!copy($custom . '/user-portal/public/icons/autumn.svg', $faviconTarget)) {
        throw new RuntimeException('Cannot install warm-autumn favicon');
    }
}
replaceOnce($root . '/resources/views/admin.blade.php',
    "  <title>{{ \$title }}</title>",
    "  <link rel=\"icon\" type=\"image/svg+xml\" href=\"/assets/admin/favicon.svg\" />\n  <title>{{ \$title }}</title>");

echo "Onenew overlay applied.\n";
