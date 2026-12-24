<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/server/core.php';

try {
    // Read only the snapshots already made public through the admin publishing flow.
    $export = tx(function () {
        $brand = one('SELECT name,tagline,description,logo,primary_color,accent_color FROM brand WHERE id=1');
        $rows = all("SELECT plan_id,payload,published_at FROM publications ORDER BY json_extract(payload,'$.plan.year') DESC,json_extract(payload,'$.plan.month') DESC");
        if (!$rows) throw new RuntimeException('There are no published plans to export. Preview and publish a plan in the admin dashboard first.');
        $plans = []; $bundles = [];
        foreach ($rows as $row) {
            $bundle = json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            $bundle['published_at'] = $row['published_at'];
            $plan = $bundle['plan'];
            $plans[] = ['id'=>$plan['id'],'month'=>$plan['month'],'year'=>$plan['year'],'title'=>$plan['title'],'published_at'=>$row['published_at']];
            $bundles[(string)$row['plan_id']] = $bundle;
        }
        return ['brand'=>$brand,'plans'=>$plans,'bundles'=>(object)$bundles,'exported_at'=>gmdate('c')];
    });
    $root = dirname(__DIR__);
    $output = getenv('PAGES_OUTPUT_DIR') ?: $root.'/docs';
    if (!is_dir($output)) mkdir($output,0755,true);
    if (!is_dir($output.'/public')) mkdir($output.'/public',0755,true);
    if (realpath($output) === realpath($root)) throw new RuntimeException('The export directory cannot be the application root.');
    foreach (['app.js','styles.css','favicon.svg'] as $name) {
        if (!copy($root.'/public/'.$name,$output.'/public/'.$name)) throw new RuntimeException('Could not copy public assets.');
    }
    $json = json_encode($export,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if (file_put_contents($output.'/data.json',$json) === false) throw new RuntimeException('Could not write the public snapshot.');
    file_put_contents($output.'/.nojekyll','');
    $title = htmlspecialchars($export['brand']['name'],ENT_QUOTES,'UTF-8');
    $html = '<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="description" content="Published monthly marketing plans, campaigns, and measurable progress."><meta name="theme-color" content="'.$export['brand']['primary_color'].'"><meta http-equiv="Content-Security-Policy" content="default-src \'self\'; script-src \'self\'; style-src \'self\' \'unsafe-inline\'; img-src \'self\' data:; connect-src \'self\'; font-src \'self\'; base-uri \'self\'; form-action \'none\'"><title>'.$title.' — Plans with purpose</title><link rel="icon" href="./public/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="./public/styles.css"><script type="module" src="./public/app.js"></script></head><body data-base="." data-view="snapshot"><div id="app"><div class="loading-screen"><span class="spinner"></span><p>Getting things ready…</p></div></div><div id="toast" role="status" aria-live="polite"></div><div id="modal-root"></div></body></html>';
    if (file_put_contents($output.'/index.html',$html) === false) throw new RuntimeException('Could not write the public page.');
    echo 'Exported '.count($export['plans'])." published plan(s) to $output. Only public content was exported; no database, sessions, or credentials were copied.\n";
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n");exit(1); }
