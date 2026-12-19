<?php
declare(strict_types=1);

use Batoi\Press\Application\{PressConnect,PressDeliveryHistory,HealthIdentity,DeliverySite};
use Batoi\Press\Core\{App,AuditLog,Config,FileStore,Request,Response};
use Batoi\Press\Security\{MfaRepository,Password,SecretStore,Totp};

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/autoload.php';
require dirname(__DIR__).'/helpers/url.php';

function expectConnect(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Press Connect assertion failed');
}

function denyConnect(callable $fn): void
{
    try { $fn(); } catch (RuntimeException) { return; }
    throw new RuntimeException('Unexpected acceptance');
}

$root=sys_get_temp_dir().'/press-connect-'.bin2hex(random_bytes(6));
$files=new FileStore();
mkdir($root.'/radpress/data',0700,true);
mkdir($root.'/public_html',0700);
foreach (['paths','routes','security','update'] as $name) {
    $files->write("$root/radpress/config/$name.json",$files->read(dirname(__DIR__)."/config/$name.json"));
}
$files->writeJson("$root/radpress/config/site.json",['base_url'=>'https://example.org/mount','name'=>'Test','theme'=>'default']);
$config=Config::load($root);
$bridge=new PressConnect($config);
$uid='49c3f3fe-edc6-4894-a0c4-0a209b9dae53';
$selection="example.$uid.$uid.$uid.sandbox.exchange.$uid";

// Exercise the actual login, MFA and delivery routes with the policy enforced.
$security=$config->security();
$security['headers']['csp_mode']='enforce';
$files->writeJson("$root/radpress/config/security.json",$security);
$password=bin2hex(random_bytes(20));
$files->writeJson("$root/radpress/config/users.json",['users'=>[[
    'username'=>'owner','role'=>'owner','password_hash'=>Password::hash($password),
]]]);
$app=new App($root);
$server=$_SERVER;
$request=static function(string $path,array $query=[],array $post=[]) use ($app): Response {
    $_SERVER=['HTTPS'=>'on','HTTP_HOST'=>'example.org','SCRIPT_NAME'=>'/mount/index.php',
        'REQUEST_URI'=>'/mount'.$path.($query?'?'.http_build_query($query):'')];
    return $app->handle(new Request($post?'POST':'GET',$path,$query,$post,$_SERVER));
};
foreach (['exchange','generated'] as $source) {
    $choice=str_replace('.exchange.',".$source.",$selection);
    $mfa=$source==='generated';
    if ($mfa) {
        $secret=Totp::generateSecret();
        (new MfaRepository($config->paths(),$files,new SecretStore($config->paths())))
            ->enable('owner',$secret,Totp::recoveryCodes(6));
    }
    $start=$request(PressConnect::PATH,['start'=>$choice]);
    expectConnect($start->headers()['Location']==='/mount/admin/login');
    $login=$request('/admin/login');
    $policy=$login->headers()['Content-Security-Policy'];
    expectConnect(in_array("form-action 'self'",explode('; ',$policy),true));
    $response=$request('/admin/login',[],['csrf_token'=>$_SESSION['csrf_token'],'username'=>'owner','password'=>$password]);
    if ($mfa) {
        expectConnect($response->headers()['Location']==='/mount/admin/login/mfa' && !isset($_SESSION['press_connect']));
        $response=$request('/admin/login/mfa',[],['csrf_token'=>$_SESSION['csrf_token'],'mfa_code'=>Totp::currentCode($secret)]);
    }
    expectConnect($response->status()===303 && !isset($_SESSION['press_connect_login']));
    $location=$response->headers()['Location'];
    expectConnect(parse_url($location,PHP_URL_PATH)==='/mount'.PressConnect::PATH && !parse_url($location,PHP_URL_HOST));
    parse_str(parse_url($location,PHP_URL_QUERY),$query);
    expectConnect($query['start']===$choice);
    $page=$request(PressConnect::PATH,$query);
    $headers=$page->headers();
    expectConnect($page->status()===200 && !isset($headers['Location']));
    expectConnect($headers['Content-Security-Policy']===$policy && $headers['Referrer-Policy']==='no-referrer'
        && $headers['Cache-Control']==='private, no-store');
    $pending=$_SESSION['press_connect'];
    expectConnect($headers['Refresh']==='0; url='.$pending['authorize'] && $pending['scope']['source']===$source);
    expectConnect(str_contains($page->content(),'href="'.htmlspecialchars($pending['authorize'],ENT_QUOTES).'"')
        && !str_contains($page->content(),$pending['verifier']));
    $direct=$request(PressConnect::PATH,['start'=>$choice]);
    expectConnect($direct->status()===303 && $direct->headers()['Location']===$_SESSION['press_connect']['authorize']);
    $request('/admin/logout',[],['csrf_token'=>$_SESSION['csrf_token']]);
    unset($_SESSION['press_connect']);
}
session_write_close();
$_SERVER=$server;
echo "Owner login and MFA resume on-site under the original CSP. Direct Studio handoff passed.\n";

foreach (['',[],str_replace('example','//foreign',$selection),$selection.'.extra',str_replace('.exchange.','.bad.',$selection)] as $bad) {
    denyConnect(fn()=>PressConnect::selection($bad));
}
foreach (['exchange','generated'] as $source) {
    $pending=$bridge->begin(str_replace('.exchange.',".$source.",$selection),'owner');
    expectConnect($pending['base']==='https://example.org/mount' && $pending['scope']['source']===$source);
    expectConnect(str_starts_with($pending['authorize'],"https://www.batoi.com/ws/example/bpstudio/press-sites/$uid/")
        && !str_contains($pending['authorize'],$pending['verifier']));
    parse_str(parse_url($pending['authorize'],PHP_URL_QUERY),$query);
    expectConnect($query['challenge']===rtrim(strtr(base64_encode(hash('sha256',$pending['verifier'],true)),'+/','-_'),'='));
    $bridge->validate($pending,'owner',$pending['state']);
    denyConnect(fn()=>$bridge->validate($pending,'other',$pending['state']));
    denyConnect(fn()=>$bridge->validate($pending,'owner',str_repeat('0',64)));
    denyConnect(fn()=>$bridge->validate(['until'=>time()-1]+$pending,'owner',$pending['state']));
    $stream=tmpfile();
    fwrite($stream,json_encode(['base'=>'https://another.example'])."\n");
    rewind($stream);
    denyConnect(fn()=>$bridge->inspect($pending,$stream));
    fclose($stream);
    (new HealthIdentity($config->paths()))->initialize(true);
    denyConnect(fn()=>$bridge->validate($pending,'owner',$pending['state']));
}
expectConnect(!file_exists($config->paths()->dataPath('security/theme-connector.json')));
$hash=hash('sha256','media');
$original='content/assets/images/site/photo.webp';
$variant="content/assets/images/derived/$hash-960.webp";
$site=[$original=>$hash];
$withCopy=$site+[$variant=>hash('sha256','resized')];
$rev=DeliverySite::rollbackRevision($site,$site);
expectConnect(DeliverySite::rollbackRevision($withCopy,$site)===$rev);
expectConnect(DeliverySite::rollbackRevision(['content/pages/about/meta.json'=>$hash]+$withCopy,$site)!==$rev);
expectConnect(DeliverySite::rollbackRevision([$original=>hash('sha256','edited')]+$withCopy,$site)!==$rev);
expectConnect(DeliverySite::rollbackRevision($withCopy,[])!==DeliverySite::rollbackRevision($site,[]));
echo "Press Connect passed for mounted HTTPS sites, both sources, owner, state, expiry and identity checks.\n";

$history=new PressDeliveryHistory($config);
foreach (['exchange','generated'] as $kind) {
    $pending=$bridge->begin(str_replace('.exchange.',".$kind.",$selection),'owner');
    $id='connect-'.substr($pending['state'],0,32);
    $scope=$pending['scope']+['artifact_digest'=>$hash];
    $key=$history->prepare($pending,$hash);
    $record=['scope'=>$scope,'stage'=>'activation','actor'=>'owner:owner','connect'=>$scope+['base_url'=>$pending['base'],'receipt'=>$key]];
    $audit=new AuditLog($config->paths(),$files);
    $audit->record('owner:owner','theme.package.activation',$id,'','failed');
    $audit->record('owner:other','theme.package.activation',$id);
    expectConnect(!$history->timeline($id,$record));
    $audit->record('owner:owner','theme.package.activation',$id);
    $times=$history->timeline($id,$record);
    expectConnect(isset($times['activation']) && !isset($times['rollback']));
    $record['events']=['activation'=>time()-12,'rollback'=>time()-2];
    $record['stage']='rollback';
    $event=$history->receipt($record);
    $seed=hash_hmac('sha256','press-events-v1|'.$key,$pending['verifier'],true);
    expectConnect(sodium_crypto_sign_verify_detached(base64_decode($event['signature']),
        "press-events-v1|$key|{$event['at']}|{$event['back']}",sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))));
    $files->writeJson($config->paths()->dataPath("integrations/theme-delivery/$id/record.json"),$record);
    $historyScope=hash('sha256',implode('|',[$pending['base'],$uid,$uid,$uid,'sandbox']));
    $entries=$history->history($historyScope);
    expectConnect(count($entries)===1 && $entries[0]['at']===$record['events']['activation'] && $entries[0]['back']===$record['events']['rollback']);
    expectConnect(!$history->history(str_repeat('f',64)));
    (new HealthIdentity($config->paths()))->initialize(true);
    expectConnect(!$history->history($historyScope));
}
expectConnect($history->handle(new Request('GET',PressDeliveryHistory::PATH,[],[],[]))->status()===403);
echo "Event signing, scoped historical timestamps and rejected requests passed.\n";
