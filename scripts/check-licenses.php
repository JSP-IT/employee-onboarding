<?php

/**
 * Checks that every locked dependency (Composer and npm) uses a licence that is compatible with distributing this
 * MIT-licensed application. Run from the repository root: php scripts/check-licenses.php
 * See docs/dependency-licenses.md for the reasoning behind the allowed list.
 */
$allowed = ['MIT', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'ISC', '0BSD', 'BlueOak-1.0.0', 'Unlicense', 'CC0-1.0'];

// Build tools only: they run during "npm run build" and are not part of the application or its output.
$buildOnly = ['MPL-2.0' => ['lightningcss']];

$problems = [];
$counts = [];

$composer = json_decode((string) file_get_contents(__DIR__.'/../composer.lock'), true, flags: JSON_THROW_ON_ERROR);
foreach ([...$composer['packages'], ...$composer['packages-dev']] as $package) {
    $licenses = $package['license'] ?? [];
    // A package offered under several licences ("BSD-3-Clause or GPL") may be used under any one of them.
    $usable = array_values(array_intersect($licenses, $allowed));
    if ($usable === []) {
        $problems[] = "composer: {$package['name']} (".(implode(', ', $licenses) ?: 'no licence').')';
    } else {
        $counts[$usable[0]] = ($counts[$usable[0]] ?? 0) + 1;
    }
}

$npm = json_decode((string) file_get_contents(__DIR__.'/../package-lock.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($npm['packages'] as $path => $package) {
    if ($path === '') {
        continue;
    }
    $name = $package['name'] ?? substr($path, strrpos($path, 'node_modules/') + strlen('node_modules/'));
    $license = $package['license'] ?? '';
    $exempt = false;
    foreach ($buildOnly[$license] ?? [] as $prefix) {
        $exempt = $exempt || str_starts_with($name, $prefix);
    }
    if (! in_array($license, $allowed, true) && ! ($exempt && ($package['dev'] ?? false))) {
        $problems[] = "npm: {$name} (".($license ?: 'no licence').')';
    } else {
        $counts[$license] = ($counts[$license] ?? 0) + 1;
    }
}

ksort($counts);
foreach ($counts as $license => $count) {
    echo str_pad($license, 16), $count, PHP_EOL;
}

if ($problems !== []) {
    fwrite(STDERR, PHP_EOL.'Dependencies with a licence that is not on the allowed list:'.PHP_EOL.'  '.implode(PHP_EOL.'  ', $problems).PHP_EOL);
    exit(1);
}

echo 'All dependency licences are allowed.', PHP_EOL;
