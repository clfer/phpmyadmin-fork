<?php

/**
 * Compares sequential and parallel PHPUnit runs (investigation only, not for upstream).
 *
 * Usage: php compare-runs.php [--outcomes-only] [--reference=seq] [--differing=FILE] RESULTS_DIR
 *
 * RESULTS_DIR holds one directory per run, named <group>-<number>, with:
 *   junit.xml   the JUnit log
 *   output.txt  what PHPUnit printed, with --display-all-issues and --no-progress
 *   exit-code   the exit code (124 or 137: stopped by the time limit)
 *   wall-time   seconds, optional: only the timed runs have it
 *   events.txt  --log-events-text, optional: counts the worker processes
 *   cpu-time    CPU seconds of all processes, optional: more than the wall time means that
 *               processes ran at the same time (event telemetry cannot tell: its clock
 *               restarts for each class that a worker runs)
 *   workers     the N given to --parallel, needed with events.txt
 *
 * --outcomes-only ignores the reporting order, the assertion counts and the output (for ParaTest).
 * --differing writes the classes of the tests that differ, one per line, to run them again alone.
 *
 * Exit code: 0 no difference, 1 differences, 2 the comparison could not be made.
 */

declare(strict_types=1);

$options = ['outcomes-only' => false, 'reference' => 'seq', 'differing' => null];
$directory = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(outcomes-only|reference|differing)(?:=(.+))?$/', $argument, $m) === 1) {
        $options[$m[1]] = $m[2] ?? true;
    } else {
        $directory = $argument;
    }
}

if ($directory === null || ! is_dir($directory)) {
    fwrite(STDERR, "Usage: php compare-runs.php [options] RESULTS_DIR\n");
    exit(2);
}

/**
 * @return array{tests: array<string, list<string>>, order: list<string>}|null
 *         outcome of each execution of each test, and the order of the tests
 */
function readJunit(string $file): array|null
{
    $document = new DOMDocument();
    if (! is_file($file) || filesize($file) === 0 || ! @$document->load($file, LIBXML_PARSEHUGE)) {
        return null;
    }

    $tests = [];
    $order = [];
    foreach ($document->getElementsByTagName('testcase') as $case) {
        $key = $case->getAttribute('class') . '::' . $case->getAttribute('name');
        $outcomes = [];
        foreach ($case->childNodes as $child) {
            if (! $child instanceof DOMElement || $child->tagName === 'system-out') {
                continue;
            }

            $type = $child->getAttribute('type');
            $outcomes[] = $child->tagName . ($type === '' ? '' : ' (' . $type . ')');
        }

        $tests[$key][] = ($outcomes === [] ? 'passed' : implode(' + ', $outcomes))
            . '|' . $case->getAttribute('assertions');
        $order[] = $key;
    }

    return ['tests' => $tests, 'order' => $order];
}

/** The output without what is expected to change from one run to the next. */
function readOutput(string $file): string
{
    $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];

    return trim(implode("\n", preg_grep('/^(Time|Parallel|Estimate|Processes): /', $lines ?: [], PREG_GREP_INVERT) ?: []));
}

function firstDifference(string $a, string $b): string
{
    $a = explode("\n", $a);
    $b = explode("\n", $b);
    for ($i = 0; ($a[$i] ?? null) === ($b[$i] ?? null); $i++) {
    }

    return sprintf('line %d: "%s" / "%s"', $i + 1, substr($a[$i] ?? '(end)', 0, 300), substr($b[$i] ?? '(end)', 0, 300));
}

/** @param list<float> $values */
function median(array $values): float
{
    sort($values);
    $middle = intdiv(count($values), 2);

    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

/** @param list<string> $executions */
function describe(array $executions, bool $outcomesOnly): string
{
    $parts = [];
    foreach ($executions as $execution) {
        [$outcome, $assertions] = explode('|', $execution);
        $parts[] = $outcomesOnly ? $outcome : $outcome . ', ' . $assertions . ' assertions';
    }

    return implode(' AND ', $parts);
}

$groups = [];
$directories = glob($directory . '/*-[0-9]*', GLOB_ONLYDIR) ?: [];
natsort($directories);
foreach ($directories as $path) {
    $name = basename($path);
    $group = substr($name, 0, (int) strrpos($name, '-'));
    $groups[$group][$name] = [
        'path' => $path,
        'junit' => readJunit($path . '/junit.xml'),
        'output' => readOutput($path . '/output.txt'),
        'exit' => is_file($path . '/exit-code') ? trim((string) file_get_contents($path . '/exit-code')) : 'missing',
        'cpu' => is_file($path . '/cpu-time') ? (float) file_get_contents($path . '/cpu-time') : null,
        'time' => is_file($path . '/wall-time') ? (float) file_get_contents($path . '/wall-time') : null,
    ];
}

$references = $groups[$options['reference']] ?? [];
$reference = reset($references);
if ($reference === false || $reference['junit'] === null) {
    fwrite(STDERR, "No usable reference run.\n");
    exit(2);
}

$outcomesOnly = $options['outcomes-only'] !== false;
$problems = 0;
$report = static function (string $run, string $kind, string $detail) use (&$problems): void {
    $problems++;
    printf("DIFFERENCE [%s] %s: %s\n", $run, $kind, $detail);
};
$differing = [];

// Tests that already vary between the reference runs say nothing about the parallel runner.
$unstable = [];
foreach ($references as $name => $run) {
    if ($run['junit'] === null) {
        $report($name, 'no JUnit log', 'exit code ' . $run['exit']);
        continue;
    }

    foreach ($reference['junit']['tests'] + $run['junit']['tests'] as $key => $_) {
        $a = $reference['junit']['tests'][$key] ?? [];
        $b = $run['junit']['tests'][$key] ?? [];
        if ($a === $b) {
            continue;
        }

        $unstable[$key] = true;
    }
}

foreach (array_keys($unstable) as $key) {
    echo 'VARIES between ' . $options['reference'] . ' runs: ' . $key . "\n";
}

printf(
    "Reference: %s, %d tests, exit code %s\n",
    array_key_first($references),
    count($reference['junit']['order']),
    $reference['exit'],
);

$compared = 0;
foreach ($groups as $group => $runs) {
    foreach ($runs as $name => $run) {
        if ($run === $reference) {
            continue;
        }

        $compared++;
        if ($run['exit'] !== $reference['exit']) {
            $hint = in_array($run['exit'], ['124', '137'], true) ? ' (stopped by the time limit)' : '';
            $report($name, 'exit code', $reference['exit'] . ' -> ' . $run['exit'] . $hint);
        }

        if (! $outcomesOnly && $run['output'] !== $reference['output']) {
            $report($name, 'output', firstDifference($reference['output'], $run['output']));
        }

        if ($run['junit'] === null) {
            if ($group !== $options['reference']) {
                $report($name, 'no JUnit log', 'exit code ' . $run['exit']);
            }

            continue;
        }

        $expected = array_diff_key($reference['junit']['tests'], $unstable);
        $actual = array_diff_key($run['junit']['tests'], $unstable);
        foreach ($expected + $actual as $key => $_) {
            $a = $expected[$key] ?? [];
            $b = $actual[$key] ?? [];
            $da = describe($a, $outcomesOnly);
            $db = describe($b, $outcomesOnly);
            if ($da === $db) {
                continue;
            }

            $kind = match (true) {
                $b === [] => 'missing test',
                $a === [] => 'extra test',
                count($b) > count($a) => 'duplicated test',
                count($b) < count($a) => 'test run fewer times',
                default => 'changed test',
            };
            $report($name, $kind, $key . ($kind === 'changed test' ? ': ' . $da . ' -> ' . $db : ''));
            $differing[strstr($key, '::', true)] = true;
        }

        if ($outcomesOnly) {
            continue;
        }

        // Only tests that both runs have, each at its first place: a lost test is reported once, above.
        $common = array_intersect_key($expected, $actual);
        $keep = static fn (array $order): array => array_values(array_unique(array_filter(
            $order,
            static fn (string $key): bool => isset($common[$key]),
        )));
        $a = $keep($reference['junit']['order']);
        $b = $keep($run['junit']['order']);
        foreach ($a as $i => $key) {
            if ($key !== $b[$i]) {
                $report($name, 'reporting order', sprintf('from test %d: %s / %s', $i + 1, $key, $b[$i]));
                break;
            }
        }
    }
}

// Worker processes: more than N means that one died and was replaced.
foreach ($groups as $runs) {
    foreach ($runs as $name => $run) {
        if (! is_file($run['path'] . '/events.txt')) {
            continue;
        }

        $events = (string) file_get_contents($run['path'] . '/events.txt');
        $workers = (int) file_get_contents($run['path'] . '/workers');
        $started = preg_match_all('/^Child Process Started \(worker for parallel test execution\)/m', $events);
        $errored = preg_match_all('/^Child Process Errored .*$/m', $events, $matches);
        printf("Workers in %s: %d started for --parallel %d, %d child processes errored\n", $name, $started, $workers, $errored);
        if ($started !== $workers || $errored > 0) {
            $report($name, 'worker processes', implode('; ', $matches[0]) ?: 'unexpected number of workers');
        }
    }
}

$referenceTimes = array_filter(array_column($references, 'time'), is_float(...));
foreach ($groups as $group => $runs) {
    $times = array_values(array_filter(array_column($runs, 'time'), is_float(...)));
    if ($times === []) {
        continue;
    }

    $cpu = array_values(array_filter(array_column($runs, 'cpu'), is_float(...)));
    printf(
        "TIME %-10s %d runs, median %.2f s, range %.2f to %.2f s, median CPU %.2f s%s\n",
        $group,
        count($times),
        median($times),
        min($times),
        max($times),
        $cpu === [] ? 0 : median($cpu),
        $referenceTimes === [] || $group === $options['reference']
            ? ''
            : sprintf(', speedup %.2f', median(array_values($referenceTimes)) / median($times)),
    );
}

if (is_string($options['differing'])) {
    file_put_contents($options['differing'], implode("\n", array_keys($differing)) . ($differing === [] ? '' : "\n"));
}

printf(
    "RESULT: %d runs compared with the reference, %d differences, %d tests vary between %s runs\n",
    $compared,
    $problems,
    count($unstable),
    $options['reference'],
);
exit($problems === 0 ? 0 : 1);
