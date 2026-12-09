<?php
/**
 * Apply profile + comparison preset into config.json
 *
 *   ddev exec php scripts/apply-profile.php --profile=profiles/example-project --preset=regression
 */
require_once dirname(__DIR__) . '/src/cli_bootstrap.php';
require_once dirname(__DIR__) . '/src/Profile.php';

cliBootstrap($argv);

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
        [$k, $v] = explode('=', substr($arg, 2), 2);
        $opts[$k] = $v;
    }
}

if (isset($opts['help']) || in_array('--help', $argv, true)) {
    echo "Usage: php scripts/apply-profile.php [--profile=profiles/foo] [--preset=regression|audit]\n";
    exit(0);
}

try {
    $config = Profile::loadConfig();
    $profile = $opts['profile'] ?? ($config['profile'] ?? null);
    $preset = $opts['preset'] ?? ($config['comparisonPreset'] ?? 'regression');
    if ($profile === null) {
        throw new InvalidArgumentException('Provide --profile= or set config.profile');
    }
    $config = Profile::applyToConfig($config, $profile, $preset);
    if (empty($config['projectId'])) {
        $config['projectId'] = basename(rtrim($profile, '/'));
    }
    Profile::saveConfig($config);
    echo "Applied profile=$profile preset=$preset → config.json\n";
    echo '  removeSelectors: ' . count($config['scenarios']['removeSelectors'] ?? []) . "\n";
    echo '  requireSameDimensions: ' . (($config['scenarios']['requireSameDimensions'] ?? false) ? 'true' : 'false') . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
