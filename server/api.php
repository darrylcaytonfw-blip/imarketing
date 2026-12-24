<?php
declare(strict_types=1);
require __DIR__ . '/models.php';

function api(string $path, string $method): never {
    if ($path === '/api/login' && $method === 'POST') {
        origin_check(); $input = body();
        $username = is_string($input['username'] ?? null) ? substr(trim($input['username']),0,100) : '';
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        rate_limit($username);
        $user = one('SELECT * FROM users WHERE username=? COLLATE NOCASE', [$username]);
        // Always perform a real password check, including for unknown usernames.
        $hash = $user['password_hash'] ?? '$2y$12$axhwjgl7fz/nHiNXoD1bi.8XbXZLTK/Eqv2mAXX/8IJC1mBW2/b6a';
        if (strlen($password)>72 || !password_verify($password, $hash) || !$user) fail(401, 'Invalid username or password.');
        $raw = random_token(); $csrf = random_token();
        tx(function () use ($raw,$csrf,$user) {
            run('DELETE FROM sessions WHERE expires_at<?', [time()]);
            run('DELETE FROM previews WHERE expires_at<?', [time()]);
            $old = session_user(); if ($old) run('DELETE FROM sessions WHERE token_hash=?', [$old['token_hash']]);
            run('INSERT INTO sessions(token_hash,user_id,csrf,expires_at) VALUES(?,?,?,?)', [hash('sha256',$raw),$user['id'],$csrf,time()+28800]);
        });
        session_cookie($raw); respond(['username'=>$user['username'],'csrf'=>$csrf]);
    }
    if ($path === '/api/public/brand' && $method === 'GET') respond(one('SELECT * FROM brand WHERE id=1'));
    if ($path === '/api/public/plans' && $method === 'GET') {
        $rows = all("SELECT json_extract(payload,'$.plan.id') AS id,json_extract(payload,'$.plan.month') AS month,json_extract(payload,'$.plan.year') AS year,json_extract(payload,'$.plan.title') AS title,published_at FROM publications ORDER BY year DESC,month DESC");
        respond($rows);
    }
    if (preg_match('~^/api/public/plans/([1-9][0-9]*)$~',$path,$m) && $method === 'GET') {
        $publication = one('SELECT payload,published_at FROM publications WHERE plan_id=?',[(int)$m[1]]);
        if (!$publication) fail(404,'This plan is not published.');
        $data = json_decode($publication['payload'],true,32,JSON_THROW_ON_ERROR); $data['published_at']=$publication['published_at']; respond($data);
    }
    if (!str_starts_with($path,'/api/admin')) fail(404,'Endpoint not found.');
    $session = require_admin($method !== 'GET');
    if ($path === '/api/admin/session' && $method === 'GET') respond(['username'=>$session['username'],'csrf'=>$session['csrf']]);
    if ($path === '/api/admin/schema' && $method === 'GET') respond(schemas());
    if ($path === '/api/admin/logout' && $method === 'POST') { body(); run('DELETE FROM sessions WHERE token_hash=?',[$session['token_hash']]); session_cookie('',true); respond(['ok'=>true]); }
    if ($path === '/api/admin/password' && $method === 'POST') {
        $input=body(); rate_limit('password:'.$session['username']);
        $user=one('SELECT * FROM users WHERE id=?',[$session['user_id']]);
        if (!is_string($input['current_password'] ?? null) || !password_verify($input['current_password'],$user['password_hash'])) fail(422,'Your current password is incorrect.',['current_password'=>'Incorrect password.']);
        if (!password_ok($input['new_password'] ?? null)) fail(422,'Use a password between 12 and 72 bytes.',['new_password'=>'Use 12–72 bytes.']);
        if ($input['new_password'] === $input['current_password']) fail(422,'Choose a different password.',['new_password'=>'Choose a different password.']);
        if (($input['confirm_password'] ?? null) !== $input['new_password']) fail(422,'The new passwords do not match.',['confirm_password'=>'Passwords do not match.']);
        $hash=password_hash($input['new_password'],PASSWORD_BCRYPT,['cost'=>12]);
        tx(function()use($hash,$session){ run('UPDATE users SET password_hash=? WHERE id=?',[$hash,$session['user_id']]); run('DELETE FROM sessions WHERE user_id=?',[$session['user_id']]); run('DELETE FROM previews WHERE user_id=?',[$session['user_id']]); });
        session_cookie('',true); respond(['ok'=>true,'message'=>'Password changed. Please sign in again.']);
    }
    if ($path === '/api/admin/brand') {
        if ($method === 'GET') respond(one('SELECT * FROM brand WHERE id=1'));
        if ($method === 'PUT') { $input=body(); $brand=tx(function()use($input){$old=one('SELECT * FROM brand WHERE id=1'); check_revision($old,$input); $values=validate('brand',$input); update_record('brand',1,[...$values,'revision'=>$old['revision']+1]);return one('SELECT * FROM brand WHERE id=1');});respond($brand); }
    }
    if ($path === '/api/admin/plans') {
        if ($method === 'GET') respond(all('SELECT p.*,s.revision AS published_revision,s.published_at FROM plans p LEFT JOIN publications s ON p.id=s.plan_id ORDER BY year DESC,month DESC'));
        if ($method === 'POST') { $input=body(); $values=validate('plans',$input); $id=insert_record('plans',$values); respond(plan_bundle($id),201); }
    }
    if (preg_match('~^/api/admin/plans/([1-9][0-9]*)(?:/(preview|publish|unpublish))?$~',$path,$m)) {
        $id=(int)$m[1];$action=$m[2]??'';
        if ($action === '' && $method === 'GET') respond(plan_bundle($id));
        if ($action === '' && $method === 'PUT') { $input=body(); tx(function()use($id,$input){$plan=plan_or_fail($id); check_revision($plan,$input); update_record('plans',$id,validate('plans',$input,$plan));bump($id);});respond(plan_bundle($id)); }
        if ($action === '' && $method === 'DELETE') { $input=body();tx(function()use($id,$input){check_revision(plan_or_fail($id),$input);run('DELETE FROM plans WHERE id=?',[$id]);});respond(['ok'=>true]); }
        if ($action === 'preview' && $method === 'POST') {
            $input=body(); $data=tx(function()use($id,$session,$input){$data=plan_bundle($id); check_revision($data['plan'],$input); $raw=random_token(); run('INSERT INTO previews(token_hash,user_id,plan_id,revision,expires_at) VALUES(?,?,?,?,?)',[hash('sha256',$raw),$session['user_id'],$id,$data['plan']['revision'],time()+900]);$data['preview_token']=$raw;return $data;});respond($data);
        }
        if ($action === 'publish' && $method === 'POST') {
            $input=body();tx(function()use($id,$input,$session){
                $data=plan_bundle($id); check_revision($data['plan'],$input);
                $preview=one('SELECT * FROM previews WHERE token_hash=? AND user_id=? AND plan_id=? AND revision=? AND expires_at>?',[hash('sha256',is_string($input['preview_token']??null)?$input['preview_token']:''),$session['user_id'],$id,$data['plan']['revision'],time()]);
                if (!$preview) fail(409,'Preview this saved revision before publishing.');
                $date=gmdate('c'); $data['plan']['status']='published'; unset($data['publication']);
                run('INSERT INTO publications(plan_id,payload,revision,published_at) VALUES(?,?,?,?) ON CONFLICT(plan_id) DO UPDATE SET payload=excluded.payload,revision=excluded.revision,published_at=excluded.published_at',[$id,json_encode($data,JSON_THROW_ON_ERROR),$data['plan']['revision'],$date]);
                run("UPDATE plans SET status='published' WHERE id=?",[$id]); run('DELETE FROM previews WHERE plan_id=?',[$id]);
            });respond(plan_bundle($id));
        }
        if ($action === 'unpublish' && $method === 'POST') { $input=body();tx(function()use($id,$input){check_revision(plan_or_fail($id),$input);run('DELETE FROM publications WHERE plan_id=?',[$id]);run("UPDATE plans SET status='draft' WHERE id=?",[$id]);bump($id);});respond(plan_bundle($id)); }
    }
    if (preg_match('~^/api/admin/(goals|audiences|campaigns|activities|budget_items|reviews)(?:/([1-9][0-9]*))?$~',$path,$m)) {
        $table=$m[1];$id=isset($m[2])?(int)$m[2]:null;
        if ($method === 'GET') {
            if ($id) respond(one("SELECT * FROM $table WHERE id=?",[$id]) ?? fail(404,'Record not found.'));
            $planId=filter_var($_GET['plan_id']??null,FILTER_VALIDATE_INT);if(!$planId)fail(422,'Select a monthly plan.'); plan_or_fail($planId);respond(all("SELECT * FROM $table WHERE plan_id=? ORDER BY id",[$planId]));
        }
        if (in_array($method,['POST','PUT','DELETE'],true)) {
            $input=body();$planId=tx(function()use($table,$id,$method,$input){
                if ($method==='POST' && $id) fail(405,'Method not allowed.');
                if ($method!=='POST' && !$id) fail(405,'Choose a record.');
                $old=$id?one("SELECT * FROM $table WHERE id=?",[$id]):null;if($id&&!$old)fail(404,'Record not found.');
                $planId=(int)($old['plan_id']??$input['plan_id']??0);$plan=plan_or_fail($planId);check_revision($plan,$input);
                if($method==='DELETE')run("DELETE FROM $table WHERE id=?",[$id]);
                else { $values=validate($table,$input,$plan);if($method==='POST')insert_record($table,['plan_id'=>$planId,...$values]);else update_record($table,$id,$values); }
                bump($planId);return $planId;
            });respond(plan_bundle($planId),$method==='POST'?201:200);
        }
    }
    fail(404,'Endpoint not found.');
}
