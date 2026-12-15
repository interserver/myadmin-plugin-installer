<?php
/**
 * The verdict of `tools/fleet-test.sh --verify-isolation`: did EVERY selected repo fail on
 * the planted canary?
 *
 * @author Joe Huss <detain@interserver.net>
 * @copyright 2026
 * @package MyAdmin
 * @category Testing
 *
 * ---------------------------------------------------------------------------------
 * WHY "NOT PASS" IS NOT "DETECTED"
 * ---------------------------------------------------------------------------------
 * The isolation check plants `$this->fail('HARNESS ISOLATION CANARY')` in the copied harness
 * and asks whether the fleet notices. A repo that failed to clone, failed to install, has no
 * phpunit, or went red for some other reason did not notice anything: it never ran the
 * copied harness, or ran it and failed before the canary could fire. Counting those as
 * "detected" made a run with no GitHub access (69 clone failures) print "isolation check
 * passed ... 69 of 69" and exit 0, which is exactly the false pass the check exists to rule
 * out. So a repo counts only when its status is `fail` AND its log contains the canary, and
 * the check passes only when every selected repo counts.
 *
 * ---------------------------------------------------------------------------------
 * USAGE
 * ---------------------------------------------------------------------------------
 *   php tools/fleet-isolation-verdict.php <work dir> <number of repos selected>
 *
 * Reads <work dir>/results/<repo>.json and <work dir>/logs/<repo>.log, as fleet-test.sh
 * writes them. Exit: 0 every selected repo failed on the canary · 1 at least one did not
 * (each is listed with its status), or the dir holds more results than repos were selected
 * (an earlier run's) · 2 bad usage (the number of repos must be at least 1).
 */

const CANARY = 'HARNESS ISOLATION CANARY';

if ($argc !== 3 || !is_dir($argv[1]) || !ctype_digit($argv[2]) || (int)$argv[2] < 1) {
    fwrite(STDERR, "usage: php tools/fleet-isolation-verdict.php <work dir> <number of repos selected>\n");
    exit(2);
}
$work = rtrim($argv[1], '/');
$total = (int)$argv[2];

$detected = 0;
$passed = 0;
$undetected = [];
$files = glob($work.'/results/*.json') ?: [];
foreach ($files as $file) {
    $result = json_decode((string)file_get_contents($file), true);
    $repo = is_array($result) && isset($result['repo']) ? (string)$result['repo'] : basename($file, '.json');
    $status = is_array($result) && isset($result['status']) ? (string)$result['status'] : 'unreadable_result';
    $log = $work.'/logs/'.$repo.'.log';
    $hitCanary = is_file($log) && strpos((string)file_get_contents($log), CANARY) !== false;
    if ($status === 'fail' && $hitCanary) {
        $detected++;
        continue;
    }
    if ($status === 'pass') {
        $passed++;
    }
    $undetected[$repo] = $status === 'fail' ? 'fail, but not on the canary' : $status;
}
$missing = max(0, $total - $detected - count($undetected));

// More results than selected repos: the work dir also holds an earlier run's results, and those
// would be counted as this run's detections (a canary from a repo this run never tested).
if (count($files) > $total) {
    echo '  ISOLATION CHECK FAILED: '.count($files)." results for {$total} selected repos; the work dir holds results"
        ." of an earlier run, so rerun with a fresh --work\n";
    exit(1);
}

if ($detected === $total) {
    echo "  isolation check passed: the planted break was detected by {$detected} of {$total} repos"
        ." (each failed on the canary)\n";
    exit(0);
}

if ($detected === 0 && $passed > 0 && $passed === $total) {
    echo "  ISOLATION CHECK FAILED: a planted failure changed nothing, so the clones are not\n";
    echo "  reading the copied harness. Every green row in a normal run is meaningless.\n";
    exit(1);
}

echo "  ISOLATION CHECK FAILED: only {$detected} of {$total} repos failed on the canary. The rest"
    ." prove nothing\n";
echo "  about isolation (a clone or install failure never ran the copied harness); fix them and rerun:\n";
ksort($undetected);
foreach ($undetected as $repo => $why) {
    printf("    %-36s %s\n", $repo, $why);
}
if ($missing > 0) {
    echo "    ({$missing} selected repo(s) wrote no result at all)\n";
}
exit(1);
