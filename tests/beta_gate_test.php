<?php
require __DIR__ . '/../server/lib/beta.php';
function checkBeta($check) { if (!$check) throw new Exception('beta gate failed'); }
$key=random_bytes(32);
$session=['uid'=>42, 'expires'=>time()+60];
$cookie=betaSeal($session,$key);
checkBeta(betaOpen($cookie,$key)===$session);
checkBeta(!betaOpen($cookie,random_bytes(32)));
checkBeta(!betaOpen(substr($cookie,2),$key));
checkBeta(!betaOpen(betaSeal(['expires'=>time()-1],$key),$key));
foreach (['','user%5Bid%5D=42','user=x&user=y','auth_date='.time().'&hash='.str_repeat('a',64).'&signature='.str_repeat('A',86)] as $v) {
    checkBeta(betaIdentity($v,time())===null);
}
echo "OK: forged, malformed, expired, wrong-key and valid session checks\n";
