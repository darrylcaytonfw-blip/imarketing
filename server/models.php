<?php
declare(strict_types=1);
function schemas(): array {
    $text = fn($label, $required = true) => ['label' => $label, 'type' => 'text', 'required' => $required];
    $area = fn($label, $required = true) => ['label' => $label, 'type' => 'textarea', 'required' => $required];
    $num = fn($label) => ['label' => $label, 'type' => 'number', 'required' => true];
    $money = fn($label) => ['label' => $label, 'type' => 'money', 'required' => true];
    $date = fn($label) => ['label' => $label, 'type' => 'date', 'required' => true];
    $select = fn($label, $options) => ['label' => $label, 'type' => 'select', 'required' => true, 'options' => $options];
    $campaign = ['label' => 'Campaign', 'type' => 'campaign', 'required' => false];
    return [
        'plans' => ['label' => 'Monthly plans', 'singular' => 'monthly plan', 'fields' => [
            'title' => $text('Plan title'), 'month' => $select('Month', range(1,12)), 'year' => ['label' => 'Year', 'type' => 'year', 'required' => true],
            'theme' => $text('Theme'), 'objective' => $area('Objective'), 'currency' => $select('Currency', ['PHP','USD','EUR','GBP','AUD','CAD','SGD','JPY','INR','AED','NZD','CHF']), 'total_budget_cents' => $money('Total budget')]],
        'goals' => ['label' => 'Goals & KPIs', 'singular' => 'goal', 'fields' => [
            'metric_name' => $text('Metric name'), 'baseline' => $num('Baseline'), 'target' => $num('Target'), 'actual' => $num('Actual value'), 'measurement_source' => $text('Measurement source')]],
        'audiences' => ['label' => 'Audience & messaging', 'singular' => 'audience', 'fields' => [
            'segment' => $text('Audience segment'), 'needs' => $area('Customer needs'), 'value_proposition' => $area('Value proposition'), 'offer' => $text('Offer'), 'key_message' => $area('Key message')]],
        'campaigns' => ['label' => 'Campaigns', 'singular' => 'campaign', 'fields' => [
            'name' => $text('Campaign name'), 'objective' => $area('Objective'), 'audience' => $text('Audience'), 'channels' => $text('Channels (comma separated)'), 'deliverables' => $area('Deliverables'), 'owner' => $text('Owner'),
            'start_date' => $date('Start date'), 'end_date' => $date('End date'), 'status' => $select('Status', ['planned','active','completed','paused']), 'budget_cents' => $money('Campaign budget'), 'success_metrics' => $area('Success metrics')]],
        'activities' => ['label' => 'Content calendar', 'singular' => 'activity', 'fields' => [
            'title' => $text('Activity title'), 'date' => $date('Date'), 'campaign_id' => $campaign, 'channel' => $text('Channel'), 'owner' => $text('Owner'), 'description' => $area('Description'), 'status' => $select('Status', ['planned','in_progress','completed','cancelled'])]],
        'budget_items' => ['label' => 'Budget & spending', 'singular' => 'budget item', 'fields' => [
            'campaign_id' => $campaign, 'channel' => $text('Channel', false), 'category' => $text('Category'), 'planned_cents' => $money('Planned amount'), 'actual_cents' => $money('Actual spending')]],
        'reviews' => ['label' => 'Reviews & actions', 'singular' => 'review', 'fields' => [
            'review_date' => $date('Review date'), 'dependencies' => $area('Dependencies', false), 'risks' => $area('Risks', false), 'decisions' => $area('Decisions', false), 'lessons' => $area('Lessons', false), 'action_items' => $area('Next action items')]],
        'brand' => ['label' => 'Brand settings', 'singular' => 'brand', 'fields' => [
            'name' => $text('Brand name'), 'tagline' => $text('Tagline'), 'description' => $area('Brand description'), 'logo' => ['label' => 'Logo', 'type' => 'logo', 'required' => false], 'primary_color' => ['label' => 'Primary color', 'type' => 'color', 'required' => true], 'accent_color' => ['label' => 'Accent color', 'type' => 'color', 'required' => true]]]
    ];
}
function validate(string $table, array $input, ?array $plan = null): array {
    $out = []; $errors = [];
    foreach (schemas()[$table]['fields'] as $key => $field) {
        $v = $input[$key] ?? null; $type = $field['type'];
        if (is_string($v)) $v = trim($v);
        $invalid = null;
        if ($field['required'] && ($v === null || $v === '')) $invalid = 'This field is required.';
        elseif ($type === 'campaign') {
            if ($v === null || $v === '') $v = null;
            elseif (!is_numeric($v) || !one('SELECT id FROM campaigns WHERE id=? AND plan_id=?', [$v, $plan['id'] ?? 0])) $invalid = 'Choose a campaign in this plan.';
            else $v = (int)$v;
        } elseif (in_array($type, ['number','money','year'], true)) {
            if (!is_numeric($v) || !is_finite((float)$v) || abs((float)$v) > 1000000000000) $invalid = 'Enter a valid number within the supported range.';
            elseif ($type === 'money' && ((float)$v < 0 || floor((float)$v) !== (float)$v)) $invalid = 'Enter a nonnegative amount in whole cents.';
            elseif ($type === 'year' && ((float)$v < 2000 || (float)$v > 2100 || floor((float)$v) !== (float)$v)) $invalid = 'Choose a year from 2000 to 2100.';
            else $v = $type === 'number' ? (float)$v : (int)$v;
        } elseif ($type === 'select') {
            if (!in_array((string)$v, array_map('strval', $field['options']), true)) $invalid = 'Choose a valid option.';
            if ($key === 'month') $v = (int)$v;
        } elseif ($type === 'date') {
            if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4))) $invalid = 'Enter a valid date.';
            elseif ($plan && substr($v, 0, 7) !== sprintf('%04d-%02d', $plan['year'], $plan['month'])) $invalid = 'The date must be within the selected month.';
        } elseif ($type === 'color') {
            if (!is_string($v) || !preg_match('/^#[a-fA-F0-9]{6}$/', $v)) $invalid = 'Use a six-digit hex color.';
        } elseif ($type === 'logo') {
            $v = $v ?? '';
            if (!is_string($v) || strlen($v) > 1500000) $invalid = 'Use a PNG, JPEG, or WebP logo under 1 MB.';
            elseif ($v !== '') {
                if (!preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~', $v, $m)) $invalid = 'Use a PNG, JPEG, or WebP logo.';
                else { $bytes = base64_decode($m[2], true); $info = $bytes ? @getimagesizefromstring($bytes) : false; if (!$info || $info['mime'] !== 'image/'.$m[1] || $info[0] > 4096 || $info[1] > 4096 || strlen($bytes) > 1048576) $invalid = 'Use an image under 1 MB and 4096 × 4096 pixels.'; }
            }
        } else {
            $v = $v ?? '';
            if (!is_string($v) || strlen($v) > ($type === 'textarea' ? 10000 : 300)) $invalid = 'This text is too long or invalid.';
        }
        if ($invalid) $errors[$key] = $invalid;
        $out[$key] = $v;
    }
    if ($table === 'campaigns' && !$errors && $out['end_date'] < $out['start_date']) $errors['end_date'] = 'End date must be on or after the start date.';
    if ($table === 'budget_items' && !$out['campaign_id'] && !$out['channel']) $errors['channel'] = 'Choose a campaign or enter a channel.';
    if ($table === 'plans' && $plan && ((int)$plan['month'] !== $out['month'] || (int)$plan['year'] !== $out['year'])) {
        foreach (['goals','audiences','campaigns','activities','budget_items','reviews'] as $child) {
            if (one("SELECT id FROM $child WHERE plan_id=? LIMIT 1", [$plan['id']])) { $errors['month'] = 'A plan with records cannot move months. Create a new monthly plan.'; break; }
        }
    }
    if ($errors) fail(422, 'Please correct the highlighted fields.', $errors);
    return $out;
}
function plan_or_fail(int $id): array { return one('SELECT * FROM plans WHERE id=?', [$id]) ?? fail(404, 'Monthly plan not found.'); }
function check_revision(array $record, array $input): void {
    if (!isset($input['expected_revision']) || (string)$input['expected_revision'] !== (string)$record['revision']) fail(409, 'This plan was changed in another window. Refresh before saving.');
}
function bump(int $id): void { run("UPDATE plans SET revision=revision+1,updated_at=strftime('%Y-%m-%dT%H:%M:%fZ','now') WHERE id=?", [$id]); }
function insert_record(string $table, array $values): int {
    $keys = implode(',', array_keys($values)); $marks = implode(',', array_fill(0,count($values),'?'));
    run("INSERT INTO $table($keys) VALUES($marks)", array_values($values));
    return (int)db()->lastInsertId();
}
function update_record(string $table, int $id, array $values): void {
    $sets = implode(',', array_map(fn($k) => "$k=?", array_keys($values)));
    run("UPDATE $table SET $sets WHERE id=?", [...array_values($values), $id]);
}
function budget_summary(array $plan, array $items, array $campaigns): array {
    $planned = array_sum(array_column($items,'planned_cents')); $actual = array_sum(array_column($items,'actual_cents'));
    $categories = [];
    foreach ($items as $item) { $k = $item['category']; $categories[$k] ??= ['category'=>$k,'planned_cents'=>0,'actual_cents'=>0]; $categories[$k]['planned_cents'] += $item['planned_cents']; $categories[$k]['actual_cents'] += $item['actual_cents']; }
    return ['total_cents' => (int)$plan['total_budget_cents'], 'planned_cents' => $planned, 'actual_cents' => $actual, 'remaining_cents' => $plan['total_budget_cents']-$actual, 'unallocated_cents' => $plan['total_budget_cents']-$planned, 'campaign_cents' => array_sum(array_column($campaigns,'budget_cents')), 'categories' => array_values($categories)];
}
function plan_bundle(int $id): array {
    $plan = plan_or_fail($id); $data = ['plan' => $plan];
    foreach (['goals','audiences','campaigns','activities','budget_items','reviews'] as $table) $data[$table] = all("SELECT * FROM $table WHERE plan_id=? ORDER BY id", [$id]);
    usort($data['activities'], fn($a,$b)=>strcmp($a['date'],$b['date']));
    $data['budget'] = budget_summary($plan, $data['budget_items'], $data['campaigns']);
    $data['publication'] = one('SELECT revision,published_at FROM publications WHERE plan_id=?', [$id]);
    return $data;
}
