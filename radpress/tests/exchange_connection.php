<?php
declare(strict_types=1);
use Batoi\Press\Application\{ExchangeConnection,HealthIdentity};
use Batoi\Press\Core\{Config,FileStore};
use Batoi\Press\Security\SecretStore;

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/autoload.php';
$root=sys_get_temp_dir().'/press-exchange-'.bin2hex(random_bytes(8));
mkdir($root,0700);
mkdir($root.'/public_html',0700);
$f=new FileStore();
$f->writeJson($root.'/radpress/config/paths.json',$f->readJson(dirname(__DIR__).'/config/paths.json'));
$f->writeJson($root.'/radpress/config/site.json',['base_url'=>'https://fixture.example.org']);
$c=Config::load($root);
$path=$c->paths()->dataPath('security/theme-connector.json');
$store=new SecretStore($c->paths());
$callback=bin2hex(random_bytes(32));
$scope=['workspace_uid'=>'workspace','application_uid'=>'app','profile_uid'=>'profile','site_uid'=>'site','environment'=>'sandbox',
    'base_url'=>'https://fixture.example.org','origin'=>'https://platform.test',
    'callback_url'=>'https://platform.test/go/ingress/interface/event/endpoint/test/provider/batoi_press/'];
$binding=$scope+['active'=>true,'certified'=>true,'callback_secret'=>$store->encrypt($callback),'client_uid'=>'old-client',
    'installation_id'=>(new HealthIdentity($c->paths()))->initialize(),'trust'=>[],'credential_sha256'=>hash('sha256',random_bytes(32))];
$f->writeJson($path,$binding);
$pem=openssl_pkey_get_details(openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>3072]))['key'];
$kid='press-'.hash('sha256',$pem);
$issuer='https://platform.test/platform-api/v1/workspaces/workspace/apps/app/press-theme-packages';
$settings=$scope+['issuer'=>$issuer,'issuer_keys'=>[$kid=>$pem],'client_uid'=>'profile','token_url'=>$issuer.'/token','expires'=>time()+1800];
$sign=static function(array $patch=[]) use ($callback,$settings): string {
    $body=json_encode($patch+$settings,JSON_THROW_ON_ERROR);
    return json_encode(['settings'=>base64_encode($body),'mac'=>hash_hmac('sha256',"press-exchange-setup-v1\n".$body,$callback)],JSON_THROW_ON_ERROR);
};
$reject=static function(string $input) use ($path,$c): void {
    $before=hash_file('sha256',$path);
    try { ExchangeConnection::import($c,$input); }
    catch (Throwable) { if (hash_file('sha256',$path)===$before) return; }
    throw new RuntimeException('Invalid import accepted or modified the site.');
};
foreach (array_keys($scope) as $key) $reject($sign([$key=>'different']));
foreach (['issuer','client_uid','token_url'] as $key) $reject($sign([$key=>'other']));
foreach ([time()-1,time()+7200] as $expiry) $reject($sign(['expires'=>$expiry]));
$reject($sign(['issuer_keys'=>['wrong-key'=>$pem]]));
$reject('{}');
$reject(str_repeat('a',8193));
$reject(str_replace('"mac":"','"mac":"0',$sign()));
$job=$c->paths()->dataPath('integrations/theme-delivery/jobs/pending.json');
$f->writeJson($job,['due'=>time()]);
$reject($sign());
$f->writeJson($job,['sent'=>time()]);
ExchangeConnection::import($c,$sign());
$after=$f->readJson($path);
$expected=bin2hex(hash_hkdf('sha256',$callback,32,'press-exchange-client-v1/'.$kid));
if ($store->decrypt($after['client_secret'])!==$expected || $after['issuer_keys']!==[$kid=>$pem] || $after['client_uid']!=='profile'
    || array_diff_assoc(array_diff_key($binding,['client_uid'=>1,'trust'=>1]),$after) || $after['trust']!==$binding['trust']) {
    throw new RuntimeException('Unexpected change to the site binding.');
}
echo "Exchange settings import checks passed.\n";
