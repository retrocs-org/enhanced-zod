<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../src/bootstrap.php';
require __DIR__.'/../src/conquest_views.php';

try {
    $file = env_value('ZOD_CONQUEST_SNAPSHOT');
    if (!str_starts_with($file, '/') || !is_dir(dirname($file))) {
        throw new RuntimeException('Configure an absolute ZOD_CONQUEST_SNAPSHOT path in an existing directory.');
    }
    $command = $argv[1] ?? '';
    if (!(($command === 'start' && $argc === 3 && conquest_name($argv[2])) ||
        ($command === 'record' && $argc === 8) ||
        ($command === 'reserve' && $argc === 10) ||
        (in_array($command, ['launch', 'cancel'], true) && $argc === 3) ||
        ($command === 'finish' && $argc === 4) ||
        ($command === 'archive' && $argc === 3 && preg_match('/\A[a-z0-9-]{1,64}\z/', $argv[2])))) {
        throw new RuntimeException('Usage: conquest.php start SEASON | record BATTLE_ID PLANET ROW COLUMN ATTACKER OUTCOME | archive ARCHIVE_ID | reserve BATTLE_ID PLANET ROW COLUMN FACTION ACCOUNT_ID SERVER_ID MAP | launch BATTLE_ID | cancel BATTLE_ID | finish BATTLE_ID OUTCOME');
    }

    $lock = fopen($file.'.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock season state.');
    $temporary = null;
    try {
        $season = conquest_snapshot($file);
        if ($season !== null) {
            $raw = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            $season['pilot'] = $raw['pilot'] ?? [];
        }
        if ($command === 'archive') {
            if ($season === null || is_link($file)) throw new RuntimeException('A valid season file is required.');
            $archive = $file.'.archive-'.$argv[2].'.json';
            if (!link($file, $archive)) throw new RuntimeException('Cannot create the archive. Check whether it already exists.');
            if (!unlink($file)) throw new RuntimeException('Archive created, but the current season is still active.');
            echo "Season archived.\n";
            exit;
        }
        if ($command === 'start') {
            if (file_exists($file) || is_link($file)) {
                throw new RuntimeException('Archive the current season before starting another.');
            }
            $season = ['season' => $argv[2], 'planets' => conquest_preview_planets(), 'battles' => [], 'pilot' => []];
        } else {
            if ($season === null || !is_array($season['battles']) || !array_is_list($season['battles'])) {
                throw new RuntimeException('A valid season is required.');
            }
            $pilot = $season['pilot'] ?? [];
            if (!is_array($pilot)) throw new RuntimeException('Invalid pilot state.');
            $id = $argv[2];
            if (!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $id)) {
                throw new RuntimeException('Invalid battle identifier.');
            }
            $reservation = $pilot[$id] ?? null;
            if ($command === 'reserve') {
                [, , , $planet, $row, $column, $attacker, $account, $server, $map] = $argv;
                if ($reservation !== null || !is_hex_id($account) ||
                    !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $server) || !conquest_name($map)) {
                    throw new RuntimeException('Invalid or already used pilot assignment.');
                }
                foreach ($pilot as $previous) {
                    if (in_array($previous['status'] ?? '', ['reserved', 'started'], true) &&
                        ($previous['expires_at'] ?? 0) > time()) {
                        throw new RuntimeException('The pilot already has an active battle.');
                    }
                }
            } elseif ($command === 'record') {
                if ($reservation !== null) throw new RuntimeException('Finish this battle through its pilot reservation.');
                [, , , $planet, $row, $column, $attacker, $outcome] = $argv;
            } else {
                if (!is_array($reservation)) throw new RuntimeException('Pilot reservation not found.');
                [$planet, $row, $column, $attacker] = $reservation['target'];
                $outcome = $argv[3] ?? '';
            }
            if (!ctype_digit($planet) || !ctype_digit($row) || !ctype_digit($column)) {
                throw new RuntimeException('Invalid territory coordinates.');
            }
            $planet = (int)$planet - 1;
            $row = (int)$row - 1;
            $column = (int)$column - 1;
            if ($command === 'reserve') {
                $rows = $season['planets'][$planet]['rows'] ?? [];
                $target = $rows[$row][$column] ?? null;
                if (($target['owner'] ?? null) !== 'neutral' ||
                    !in_array($attacker, conquest_attackers($rows, $column, $row), true) ||
                    (isset($target['map']) && $target['map'] !== $map)) {
                    throw new RuntimeException('A pilot battle must target an adjacent Neutral territory on its assigned map.');
                }
                foreach ($season['battles'] as $battle) {
                    if (($battle['id'] ?? null) === $id) throw new RuntimeException('Battle identifier already used.');
                }
                $pilot[$id] = [
                    'target' => array_slice($argv, 3, 4),
                    'account' => $account, 'server' => $server, 'map' => $map,
                    'points' => $target['control_points'] ?? 3,
                    'status' => 'reserved', 'expires_at' => time() + 300,
                ];
            } elseif (in_array($command, ['launch', 'cancel'], true)) {
                if ($reservation['status'] !== 'reserved' || $reservation['expires_at'] <= time()) {
                    throw new RuntimeException('Only an active reservation can be launched or cancelled.');
                }
                $pilot[$id]['status'] = $command === 'launch' ? 'started' : 'cancelled';
                if ($command === 'launch') $pilot[$id]['expires_at'] = time() + 2700;
            }
            $season['pilot'] = $pilot;
            if (in_array($command, ['record', 'finish'], true)) {
                $identity = ['id' => $id, 'planet_index' => $planet, 'row' => $row,
                    'column' => $column, 'attacker' => $attacker, 'outcome' => $outcome];
                foreach ($season['battles'] as $battle) {
                    if (($battle['id'] ?? null) !== $id) continue;
                    if (array_intersect_key($battle, $identity) != $identity) {
                        throw new RuntimeException('Battle identifier already has a different outcome.');
                    }
                    echo "Battle already recorded.\n";
                    exit;
                }
                $target = $season['planets'][$planet]['rows'][$row][$column] ?? null;
                if ($target === null) throw new RuntimeException('Territory does not exist.');
                if ($command === 'finish' && ($reservation['status'] !== 'started' || $reservation['expires_at'] <= time() ||
                    $target['owner'] !== 'neutral' || ($target['control_points'] ?? 3) !== $reservation['points'])) {
                    throw new RuntimeException('Pilot battle was not started, expired, or its sector changed.');
                }
                if ($command === 'finish') $season['pilot'][$id]['status'] = 'completed';
                $rows = $season['planets'][$planet]['rows'];
                $season['planets'][$planet]['rows'] = conquest_resolve_battle($rows, $column, $row, $attacker, $outcome);
                $updated = $season['planets'][$planet]['rows'][$row][$column];
                array_unshift($season['battles'], $identity + [
                    'planet' => $season['planets'][$planet]['name'],
                    'sector' => $target['name'],
                    'owner_before' => $target['owner'],
                    'owner_after' => $updated['owner'],
                    'points_before' => $target['control_points'] ?? 3,
                    'points_after' => $updated['control_points'],
                    'result' => match ($outcome) {
                        'attacker_win' => $attacker,
                        'defender_win' => $target['owner'] === 'neutral' ? 'neutral' : $target['owner'],
                        'draw' => 'draw',
                    },
                    'finished_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            }
        }
        foreach ($season['planets'] as &$planetData) unset($planetData['counts']);
        unset($planetData);
        $season['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $json = json_encode($season, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
        if (strlen($json) > 131072) throw new RuntimeException('Season snapshot has reached its size limit.');
        $temporary = tempnam(dirname($file), '.conquest-');
        if ($temporary === false || file_put_contents($temporary, $json) !== strlen($json) ||
            !chmod($temporary, file_exists($file) ? (fileperms($file) & 0777) : 0640) || !rename($temporary, $file)) {
            throw new RuntimeException('Unable to publish the season snapshot.');
        }
        echo match ($command) {
            'start' => "Season started.\n",
            'reserve' => "Pilot battle reserved.\n",
            'launch' => "Pilot battle marked started.\n",
            'cancel' => "Pilot battle cancelled.\n",
            default => "Battle recorded.\n",
        };
    } finally {
        if (is_string($temporary) && is_file($temporary)) unlink($temporary);
        fclose($lock);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
