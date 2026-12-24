<?php
declare(strict_types=1);
require __DIR__ . '/server/core.php';
try {
    secure_headers();
    $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
    $base = config()['base'];
    if ($base && $path !== $base && !str_starts_with($path, $base.'/')) fail(404,'Page not found.');
    $path = $base ? substr($path,strlen($base)) : $path;
    $path = rtrim($path,'/') ?: '/';
    if (str_starts_with($path,'/api/')) { require __DIR__.'/server/api.php'; api($path,$_SERVER['REQUEST_METHOD']); }
    if (!in_array($path,['/','/admin','/admin/login'],true)) { http_response_code(404); echo 'Page not found.'; exit; }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') fail(405,'Method not allowed.');
    $session = $path === '/' ? null : session_user();
    if ($path === '/admin' && !$session) { header('Location: '.$base.'/admin/login'); exit; }
    if ($path === '/admin/login' && $session) { header('Location: '.$base.'/admin'); exit; }
    header('Content-Type: text/html; charset=utf-8');
    $escapedBase = htmlspecialchars($base, ENT_QUOTES);
    $view = $path === '/admin/login' ? 'login' : ($path === '/admin' ? 'admin' : 'public');
    ?><!doctype html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="description" content="A clear direction for every month. Marketing plans, campaigns, and measurable progress."><meta name="theme-color" content="#5b6b48"><title>iMarketing — Plans with purpose</title><link rel="icon" href="<?=$escapedBase?>/public/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="<?=$escapedBase?>/public/styles.css"><script type="module" src="<?=$escapedBase?>/public/app.js"></script></head>
<body data-base="<?=$escapedBase?>" data-view="<?=$view?>"><div id="app"><div class="loading-screen"><span class="spinner"></span><p>Getting things ready…</p></div></div><div id="toast" role="status" aria-live="polite"></div><div id="modal-root"></div></body></html><?php
} catch (ApiError $e) { respond(['error'=>$e->getMessage(),'fields'=>$e->fields],$e->status); }
catch (PDOException $e) {
    if (str_contains($e->getMessage(),'UNIQUE constraint failed: plans.year, plans.month')) respond(['error'=>'A plan already exists for this month.','fields'=>['month'=>'Choose a different month or edit the existing plan.']],422);
    error_log('iMarketing database error: '.$e->getCode()); respond(['error'=>'The database could not complete the request. Try again.'],500);
} catch (Throwable $e) { error_log('iMarketing server error: '.$e->getMessage()); respond(['error'=>'Something went wrong on the server. Try again.'],500); }
