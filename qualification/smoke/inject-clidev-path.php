<?php
declare(strict_types=1);
$path = $argv[1] ?? '/work/composer.json';
$clidev = $argv[2] ?? '/ro/clidev';
$j = json_decode((string) file_get_contents($path), true);
if (!is_array($j)) {
    fwrite(STDERR, "bad composer.json\n");
    exit(1);
}
$repos = [];
foreach ($j['repositories'] ?? [] as $r) {
    if (($r['type'] ?? '') === 'path' && str_contains((string) ($r['url'] ?? ''), 'clidev')) {
        continue;
    }
    $repos[] = $r;
}
array_unshift($repos, [
    'type' => 'path',
    'url' => $clidev,
    'options' => [
        'symlink' => false,
        'versions' => ['gemvc/cli-dev' => '2.0.0-dev'],
    ],
]);
$j['repositories'] = $repos;
file_put_contents($path, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "injected_path_repo_clidev=1\n";
