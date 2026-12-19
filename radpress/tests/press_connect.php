<?php
declare(strict_types=1);

use Batoi\Press\Application\{PressConnect,PressDeliveryHistory,HealthIdentity,DeliverySite};
use Batoi\Press\Core\{AuditLog,Config,FileStore,Request};

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/autoload.php';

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
