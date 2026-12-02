<?php

require_once __DIR__.'/../../Support/race.php';

/*
 * Release-candidate audit A2/A4: real concurrency with independent PHP processes on a file SQLite database (WAL),
 * not sequential calls. Every outcome must be either applied or rejected as stale/refused — never a server error
 * (SQLITE_BUSY), never two decisions on the same version, never an acquisition based on a cancelled order.
 */

it('accepts exactly one of several simultaneous decisions on the same order version; the others are stale (no SQLITE_BUSY error)', function () {
    $db = raceDb();
    $o = raceRun($db, [['prep_order', '-']])[0];
    $arg = $o['id'].':'.$o['version'];
    $results = raceRun($db, [['order_approve', $arg], ['order_cancel', $arg], ['order_approve', $arg], ['order_cancel', $arg]]);
    $codes = array_column($results, 'result');
    expect($codes)->not->toContain('error', json_encode($results))
        ->and(array_count_values($codes)['ok'] ?? 0)->toBe(1, json_encode($results))
        ->and(array_count_values($codes)['stale'] ?? 0)->toBe(3, json_encode($results));
    $row = (new PDO('sqlite:'.$db))->query('select version, history from imaging_orders where id = '.(int) $o['id'])->fetch(PDO::FETCH_ASSOC);
    $decisions = array_filter(json_decode($row['history'], true), fn ($h) => str_starts_with($h['event'], 'proposal_') && in_array($h['event'], ['proposal_approve', 'proposal_cancel'], true));
    expect((int) $row['version'])->toBe($o['version'] + 1)->and(count($decisions))->toBe(1);
})->skip(fn () => ! is_file(base_path('.env')), 'needs the app key from .env for worker processes');

it('accepts exactly one of two simultaneous radiologist decisions on the same case version', function () {
    $db = raceDb();
    $ref = (new PDO('sqlite:'.$db))->query("select c.reference from imaging_cases c join institutions i on i.id = c.institution_id where i.slug = 'demo-sp' and c.scenario = 'routine' order by c.id limit 1")->fetchColumn();
    $prep = raceRun($db, [['prep_escalated', $ref]])[0];
    expect($prep['state'] ?? null)->toBe('ESCALATED', json_encode($prep));
    $results = raceRun($db, [['case_decide', $ref.':'.$prep['version'].':approve'], ['case_decide', $ref.':'.$prep['version'].':decline']]);
    $codes = array_column($results, 'result');
    sort($codes);
    expect($codes)->toBe(['ok', 'stale'], json_encode($results));
    $pdo = new PDO('sqlite:'.$db);
    expect((int) $pdo->query("select count(*) from clinician_decisions d join imaging_cases c on c.id = d.imaging_case_id where c.reference = '$ref'")->fetchColumn())->toBe(1);
})->skip(fn () => ! is_file(base_path('.env')), 'needs the app key from .env for worker processes');

it('never records an acquisition that depends on an order cancelled first (acquisition vs. cancellation race)', function () {
    $db = raceDb();
    $ref = (new PDO('sqlite:'.$db))->query("select c.reference from imaging_cases c join institutions i on i.id = c.institution_id where i.slug = 'demo-sp' and c.scenario = 'routine' order by c.id limit 1")->fetchColumn();
    $prep = raceRun($db, [['prep_ready_linked', $ref]])[0];
    expect($prep['state'] ?? null)->toBe('READY_FOR_ACQUISITION', json_encode($prep));
    $results = raceRun($db, [['acquire', $ref.':'.$prep['version']], ['order_cancel', $prep['order'].':'.$prep['orderVersion']]]);
    expect(array_column($results, 'result'))->not->toContain('error', json_encode($results));
    $pdo = new PDO('sqlite:'.$db);
    $state = $pdo->query("select state from imaging_cases where reference = '$ref'")->fetchColumn();
    $cancelled = $pdo->query('select status from imaging_orders where id = '.(int) $prep['order'])->fetchColumn() === 'cancelled';
    $acqId = (int) $pdo->query("select max(id) from audit_events where event_type = 'workflow.record_acquisition'")->fetchColumn();
    $cancelId = (int) $pdo->query("select max(id) from audit_events where event_type = 'order.cancel'")->fetchColumn();
    if ($state === 'ACQUISITION_COMPLETE') {
        // The acquisition committed first; a later cancellation is recorded after it.
        expect(! $cancelled || $acqId < $cancelId)->toBeTrue(json_encode([$results, $acqId, $cancelId]));
    } else {
        expect($cancelled)->toBeTrue(json_encode($results))->and($state)->toBe('HOLD');
    }
})->skip(fn () => ! is_file(base_path('.env')), 'needs the app key from .env for worker processes');
