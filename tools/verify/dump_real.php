<?php
require __DIR__.'/web.php';
$u = App\Models\User::factory()->create();
login($u);
$r = web('GET', '/referral'); file_put_contents('/tmp/referral.html', $r['body']);
$a = web('GET', '/api/v1/me/referral-center?page=1&per_page=20', [], [], true); file_put_contents('/tmp/real_referral.json', $a['body']);
$b = web('GET', '/api/v1/me/bank-accounts', [], [], true); file_put_contents('/tmp/real_banks.json', $b['body']);
echo "html ".strlen($r['body'])." bytes; referral json ".strlen($a['body'])."; banks json ".strlen($b['body'])."\n";
