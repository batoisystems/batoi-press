<?php
declare(strict_types=1);
use Batoi\Press\Core\{Config,FileStore,DeliveryPackage as P};
use Batoi\Press\Application\DeliverySite as S;
use Batoi\Press\Application\{DeliveryConnector as Connector,DeliveryTransport,ThemeDelivery as Service,HealthIdentity};
use Batoi\Press\Core\{Request,App,ThemeInstaller};
use Batoi\Press\Security\SecretStore;
use BuildPressPackageDelivery as Platform;
if (PHP_SAPI!=='cli') exit(1);
ob_start();
chdir(dirname(__DIR__,2));
require 'radpress/autoload.php';
foreach(['url','esc','date'] as $f)require "radpress/helpers/$f.php";

$d='../batoi-www/output/playwright/press-real-estate-1.2.0-batoi-systems-mit';

function rejected(callable $action): void {
    try { $action(); } catch (Throwable) { return; }
    throw new RuntimeException('Expected rejection');
}
rejected(fn()=>Service::choice('{"mode":"sample"}'));
rejected(fn()=>Service::id('../bad'));
P::check((new App(getcwd()))->handle(new Request('POST',Connector::PREFIX.'install',[],[],[]))->status()===403);
// Check the shipped defaults even when the optional Platform fixtures are absent.
$pins = P::pins();
$bundled = [];
foreach ($pins['seed'] as $file => $hash) {
    $bundled[$file] = hash_file('sha256', "radpress/content/$file");
}
P::check($bundled === $pins['seed'] && S::contentState($bundled) === 'standard', 'Bundled content changed');
P::check(S::contentState([]) === 'empty');
$previous = array_replace($bundled, $pins['seed_home_4_20']);
P::check(S::contentState($previous) === 'standard', 'Original homepage on upgraded site');
foreach ($pins['seed_home_4_20'] as $file => $hash) {
    P::check(S::contentState([$file => $hash] + $bundled) === 'populated', 'Mixed homepage versions');
}
P::check(S::contentState(array_replace($previous, ['pages/about/body.html' => hash('sha256', 'edited')])) === 'populated');
P::check(S::contentState($bundled + ['pages/extra/body.html' => hash('sha256', 'extra')]) === 'populated');
if (!is_file("$d/review.json")) { echo "SKIP candidate integration (requires Platform fixtures)\n"; exit; }
require '../batoi-www/rad/ms/build/BuildPressThemePackage.cls.php';
require '../batoi-www/rad/ms/build/BuildPressPackageDelivery.cls.php';
$f=new FileStore;
$challenge=$f->readJson("$d/key-check.json");
$public=P::key(['exchange'=>$f->readJson("$d/publisher-keys.json")],'exchange',$challenge['kid']);
P::check(sodium_crypto_sign_verify_detached(base64_decode($challenge['signature']),$challenge['challenge'],$public));
P::check(!sodium_crypto_sign_verify_detached(base64_decode($challenge['signature']),$challenge['challenge'].'!',$public));
echo "Verified publisher challenge ".hash('sha256',$public)."\n";

$mount=($argv[1]??'')==='root'?'':'/site';
$r=sys_get_temp_dir().'/tdtest-'.bin2hex(random_bytes(4));echo "$r\n";
mkdir($r,0700);mkdir("$r/radpress/data",0700,true);
foreach(['paths','routes','update','security'] as $n)$f->write("$r/radpress/config/$n.json",file_get_contents("radpress/config/$n.json"));
$f->writeJson("$r/radpress/config/site.json",['base_url'=>'https://example.test'.$mount,'name'=>'Test','theme'=>'default']);
$f->writeJson("$r/radpress/config/paths.json",['public_root'=>realpath('public_html')]+$f->readJson('radpress/config/paths.json'));
mkdir("$r/radpress/content");
$f->write("$r/radpress/uif/manifest.json",$f->read('radpress/uif/manifest.json'));
$c=Config::load($r);$s=new S($c);
$key=sodium_crypto_sign_keypair();$pk=sodium_crypto_sign_publickey($key);$sk=sodium_crypto_sign_secretkey($key);
$source=in_array($argv[1]??'', ['hotel','portfolio','refined','no-icon'],true)?'generated':'exchange';
$trust=[$source=>['test'=>['publisher_uid'=>P::PUBLISHER,'alg'=>'Ed25519','public_key'=>base64_encode($pk),'sha256'=>hash('sha256',$pk),'active'=>true]]];
$req=['source'=>$source,'source_uid'=>'rev','environment'=>'sandbox','application_uid'=>'app'];
if($source==='exchange'){
$meta=$f->readJson("$d/review.json");foreach($meta['components'] as $name=>$hash)$files[$name]=$f->read("$d/package/$name");unset($meta['components']);
$meta+=['publisher_uid'=>P::PUBLISHER,'checks'=>$f->readJson("$d/browser.json")['checks']+array_fill_keys(explode(' ','rights target admin maps content mobile desktop approval'),true)];
}else{
$fixture=$argv[1]==='no-icon'?'hotel':$argv[1];
$z=new ZipArchive;$z->open(($argv[2]??'/tmp/td2-new').'/'.$fixture.'/package.zip');for($i=0;$i<$z->numFiles;$i++)$files[$z->getNameIndex($i)]=$z->getFromIndex($i);
if ($argv[1]==='no-icon') $files['media/logo.png']=$files['media/sunset.png']; // Rectangular logo.
$meta=['source'=>$source,'revision_uid'=>'rev','environment'=>'sandbox','application_uid'=>'app','slug'=>'press-deploy-test-11','version'=>'1.0.0','press'=>'4.14.1','kit'=>'batoi-press-uif-theme-kit/v2','uif'=>'4.2.0','checks'=>array_fill_keys(explode(' ','uif templates links responsive accessibility media contrast'),true),'origin_hash'=>hash('sha256',$c->site()['base_url']),'evidence_digest'=>hash('sha256','test'),'reviewed_digest'=>hash('sha256',P::json(BuildPressThemePackage::inventory($files)))];}
$bytes=BuildPressThemePackage::sign($files,$meta,'test',base64_encode($sk));file_put_contents("$r/a.zip",$bytes);
$req['artifact_digest']=hash('sha256',$bytes);
$installer=new ThemeInstaller($c->paths());
$installer->copyDirectory('radpress/theme/default',$c->paths()->themePath('default'));
$scenario=$argv[1]??'empty';
$only=in_array($scenario,['theme','standard-theme'],true);
if ($scenario==='standard') $f->writeJson($c->paths()->configPath('integrations.json'),['google_maps_embed'=>true]);
if (in_array($scenario,['standard','populated','standard-theme'])) {
    foreach (P::pins()['seed'] as $name=>$hash) $f->write($c->paths()->contentPath($name),$f->read("radpress/content/$name"));
    if ($scenario==='populated') {
        $f->write($c->paths()->contentPath('assets/images/customer.txt'),'preserve');
        $f->write($c->paths()->contentPath('assets/images/real-estate-1-2-0/hero.webp'),'customer file');
        $f->write($c->paths()->contentPath('assets/images/real-estate-1-2-0/avenor-site-icon.png'),'customer icon');
        $f->write($c->paths()->contentPath('assets/images/site/customer.png'),$f->read('public_html/assets/img/batoi-press/press-color-tile-32.png'));
        $f->writeJson($c->paths()->configPath('site.json'),['favicon'=>'/assets/images/site/customer.png']+$c->site());
        $c=Config::load($r);
    }
}
$other=sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
$trust[$source==='exchange'?'generated':'exchange']['other']=['active'=>true,'public_key'=>base64_encode($other),'sha256'=>hash('sha256',$other),'alg'=>'Ed25519','publisher_uid'=>P::PUBLISHER];
$inactive=$trust;
$inactive[$source]['test']['active']=false;
rejected(fn()=>P::verify("$r/a.zip",$req,$inactive,$c->site()['base_url'],$c->update()['current_version']));
$package=P::verify("$r/a.zip",$req,$trust,$c->site()['base_url'],$c->update()['current_version']);
$z=new ZipArchive;
copy("$r/a.zip","$r/tampered.zip");
$z->open("$r/tampered.zip");
$z->addFromString('starter.json','{}');
$z->close();
rejected(fn()=>P::verify("$r/tampered.zip",['artifact_digest'=>hash_file('sha256',"$r/tampered.zip")]+$req,$trust,$c->site()['base_url'],$c->update()['current_version']));
$secret=bin2hex(random_bytes(32));
$credential=bin2hex(random_bytes(32));
$store=new SecretStore($c->paths());
$scope=['workspace_uid'=>'workspace','application_uid'=>'app','profile_uid'=>'profile','site_uid'=>'site','environment'=>'sandbox'];
$rsa=openssl_pkey_new(['private_key_bits'=>2048]);
$binding=$scope+['installation_id'=>(new HealthIdentity($c->paths()))->initialize(),'base_url'=>$c->site()['base_url'],'origin'=>'https://platform.test',
 'callback_url'=>'https://platform.test/go/ingress/interface/test/endpoint/test/provider/batoi_press/','client_uid'=>'client','credential_sha256'=>hash('sha256',$credential),
 'active'=>true,'certified'=>true,'operations'=>['site.verify'=>'read'],'callback_secret'=>$store->encrypt($secret),'client_secret'=>$store->encrypt(bin2hex(random_bytes(20))),
 'issuer_keys'=>['fixture'=>openssl_pkey_get_details($rsa)['key']],'issuer'=>'https://platform.test','token_url'=>'https://platform.test/token','trust'=>$trust];
foreach (Service::STAGES as $stage=>$role) $binding['operations']['theme.package.'.$stage]=$role;
$encode=static fn($str)=>rtrim(strtr(base64_encode($str),'+/','-_'),'=');
$claims=['aud'=>'batoi-platform-api','scope'=>'press-theme-packages:download','site_uid'=>'site'];
$jwt=$encode(P::json(['kid'=>'fixture','alg'=>'RS256'])).'.'.$encode(P::json($claims+['iss'=>$binding['issuer'],'iat'=>time(),'exp'=>time()+60,'jti'=>'sample-id','sub'=>'sample-client']));
openssl_sign($jwt,$signature,$rsa,OPENSSL_ALGO_SHA256);
$jwt.='.'.$encode($signature);
DeliveryTransport::validateToken($jwt,$claims,$binding);
rejected(fn()=>DeliveryTransport::validateToken($jwt,['site_uid'=>'other']+$claims,$binding));
rejected(fn()=>$installer->install("$r/a.zip",'package.zip'));
$bindingFile=$c->paths()->dataPath('security/theme-connector.json');
$f->writeJson($bindingFile,['certified'=>false]+$binding);
P::check(!isset((new Connector($c))->capabilities()['theme.package']));
$f->writeJson($bindingFile,$binding);
$user=['username'=>'tester','role'=>'owner'];
$f->writeJson($c->paths()->configPath('users.json'),['users'=>[$user]]);
$session=new Batoi\Press\Security\Session('batoi_press_session',$c->paths()->dataPath('sessions'));
$session->set('auth_user','tester');
$csrf=new Batoi\Press\Security\Csrf($session);
$admin=new Batoi\Press\Admin\DeliveryController($c,$csrf,$user);
P::check($admin->submit(new Request('POST','/admin/themes/delivery',[],['confirm'=>'yes'],[]))->status()===403);
$transport=new class($c->paths(),$binding) extends DeliveryTransport {
    public string $bytes;
    public array $events=[];
    public bool $offline=false;
    public function download(array $r): string { return $this->bytes; }
    public function send(string $body,array $headers): void { $this->events[]=[$body,$headers]; if ($this->offline) throw new RuntimeException('offline'); }
};
$transport->bytes=$bytes;
$connector=new Connector($c,$transport);
$service=new Service($c,$trust);
$initial=$service->revision();
$second=sys_get_temp_dir().'/td-control-'.bin2hex(random_bytes(6));
mkdir($second,0700);
$f->writeJson("$second/radpress/config/paths.json",$f->readJson("$r/radpress/config/paths.json"));
$f->writeJson("$second/radpress/config/site.json",$c->site());
$independent=Config::load($second);
(new HealthIdentity($independent->paths()))->initialize();
$f->writeJson($independent->paths()->dataPath('security/theme-connector.json'),$binding);
rejected(fn()=>new Connector($independent));
$control=S::inventory($independent->paths());
$profile=['a_press_instance_url'=>$binding['base_url'],'a_environment'=>'sandbox','a_press_site_uid'=>'site','a_integration_binding_uid'=>'binding','a_environment_id'=>1,
 'a_remote_revision'=>$initial,'a_callback_endpoint_uid'=>'test','a_health_status'=>'healthy','a_lifecycle_status'=>'ready','a_public_identity_status'=>'verified'];
$delivery=['uid'=>'sample','a_target_hash'=>Platform::target($profile),'a_source_kind'=>$source,'a_source_uid'=>'rev','a_artifact_digest'=>$req['artifact_digest'],
 'a_expected_revision'=>$initial,'a_content_json'=>'{"mode":"inspect"}'];
foreach (['verify',...array_keys(Service::STAGES)] as $stage) {
    $verify=$stage==='verify';
    $path=$verify?Connector::VERIFY:Connector::PREFIX.$stage;
    $op=$verify?'site.verify':'theme.package.'.$stage;
    $input=$verify?['expected_revision'=>'']:Platform::input($delivery,$stage,'https://platform.test/platform-api/v1/workspaces/workspace/apps/app/press-theme-packages/sample/result');
    $data=$scope+$input+['contract'=>$verify?'batoi.press.control/1.0.0':'batoi.press.control/2.0.0','operation'=>$op,
     'callback'=>['url'=>$binding['callback_url'],'contract_key'=>'batoi.press.event','contract_version'=>'1.0.0','event_type'=>$verify?'press.site.verification.completed':"press.$op.completed"]];
    $key=$verify?'verify-test':'press-package-'.$input['request_digest'];
    $make=fn($patch=[],$token=null)=>new Request('POST',$path,[],[],['HTTPS'=>'on','HTTP_HOST'=>'example.test','REQUEST_URI'=>$mount.$path,'CONTENT_TYPE'=>'application/json',
     'HTTP_AUTHORIZATION'=>'Bearer '.($token??$credential),'HTTP_IDEMPOTENCY_KEY'=>$key,'HTTP_X_BATOI_TRACE_ID'=>'test-trace'],P::json($patch+$data));
    foreach (['workspace_uid','site_uid','extra'] as $field) rejected(fn()=>$connector->accept($make([$field=>'wrong'])));
    rejected(fn()=>$connector->accept($make([],str_repeat('a',40))));
    if ($stage==='activation') {
        if ($scenario==='root' && function_exists('pcntl_fork') && function_exists('posix_kill')) {
            $pid=pcntl_fork();
            P::check($pid>=0);
            if ($pid===0) {
                $writes=0;
                $crash=new Service($c,$trust,static function() use (&$writes) {
                    if (++$writes===4) posix_kill(getmypid(),SIGKILL);
                });
                $crash->execute($data,'studio:client');
                exit(2);
            }
            pcntl_waitpid($pid,$status);
            P::check(pcntl_wifsignaled($status) && pcntl_wtermsig($status)===SIGKILL && is_file($service->root.'/pending.json'));
            P::check((new App($r))->handle(new Request('GET','/',[],[],[]))->status()===503);
            $service->locked(static fn()=>null);
            P::check($service->revision()===$initial);
            echo "Worker termination recovered after four writes\n";
        }
        $failure=new Service($c,$trust,static fn()=>throw new RuntimeException('interrupted'));
        try { $failure->execute($data,'studio:client'); throw new RuntimeException('Expected interruption'); }
        catch (Throwable $e) { if ($e->getMessage()!=='interrupted') throw $e; }
        P::check($initial===$service->revision());
        echo "Partial activation recovered\n";
    }
    $receipt=(new App($r))->handle($make());
    P::check($receipt->status()===202 && $receipt->content()===$connector->accept($make())->content(),$stage.' receipt');
    rejected(fn()=>$connector->accept($make(['expected_revision'=>str_repeat('f',64)])));
    if ($verify) {
        $transport->offline=true;
        P::check($connector->work()===0);
        [$originalBody]=array_pop($transport->events);
        $transport->offline=false;
        $file=$service->root.'/jobs/'.hash('sha256',$key).'.json';
        $f->writeJson($file,['due'=>0]+$f->readJson($file));
    }
    P::check($connector->work()===1 && $connector->work()===0);
    [$body,$headers]=array_pop($transport->events);
    if ($verify) P::check($originalBody===$body);
    $time=explode(': ',$headers[1])[1];
    $uid=explode(': ',$headers[2])[1];
    P::check($headers[3]==='X-Batoi-Signature: sha256='.hash_hmac('sha256',"$time\n$uid\n$body",$secret));
    $event=json_decode($body,true)['data'];
    if ($event['status']!=='succeeded') {
        echo "$stage ".$event['reason']."\n";
        $service->execute($data,'studio:client',"$r/a.zip");
        throw new RuntimeException('Failed callback');
    }
    if ($verify) {
        $profile['a_capability_snapshot_json']=P::json($event['capabilities']);
        echo $profile['a_capability_snapshot_json']."\n";
        continue;
    }
    $delivery['a_delivery_status']=Platform::STAGES[$stage][1];
    $delivery=array_replace($delivery,Platform::evidence($profile,$delivery,$event,$stage));
    $profile['a_remote_revision']=$event['remote_revision'];
    if ($stage==='preflight') {
        $report=$event['preflight'];
        if ($scenario==='populated') {
            // Exercise the owner-facing Exchange route with a real signed stream, without a network call.
            $connect=new Batoi\Press\Application\PressConnect($c);
            $pending=['base'=>$binding['base_url'],'state'=>bin2hex(random_bytes(32)),'owner'=>'tester',
                'studio'=>'https://platform.test/studio','scope'=>['site_uid'=>$binding['installation_id']]+$scope+$req];
            unset($pending['scope']['artifact_digest']);
            $stream=tmpfile();
            fwrite($stream,P::json($pending+['digest'=>$req['artifact_digest'],'expires'=>time()+120,'trust'=>$trust])."\n".$bytes);
            rewind($stream);
            $parent=$connect->inspect($pending,$stream);
            fclose($stream);
            $path='/admin/themes/delivery';
            $server=['HTTPS'=>'on','HTTP_HOST'=>'example.test','REQUEST_URI'=>$mount.$path];
            $get=fn($id)=>$admin->submit(new Request('GET',$path,['delivery'=>$id],[],$server))->content();
            $submit=fn($id,$step,$extra=[])=>$admin->submit(new Request('POST',$path,[],[
                'csrf_token'=>$csrf->token(),'delivery'=>$id,'revision'=>$service->revision($step==='rollback'?$service->record($id):null),
                'step'=>$step,'confirm'=>'yes','mode'=>'theme']+$extra,$server));
            P::check(str_contains($get($parent),'name="import_demo" value="yes">'),'demo must be opt-in');
            P::check($submit($parent,'install',['examples'=>['pages:about-us']])->status()===303);
            P::check($submit($parent,'activation')->status()===303);
            $originalPage=$f->read($c->paths()->contentPath('pages/about-us/meta.json'));
            $installedRevision=$service->revision();
            $start=$submit($parent,'demo',['import_demo'=>'yes']);
            P::check($start->status()===303,'owner review');
            parse_str(parse_url($start->headers()['Location'],PHP_URL_QUERY),$query);
            $child=$query['delivery'];
            P::check(str_contains($get($child),'name="import_demo" value="yes" checked') && str_contains($get($child),'Keep existing'));
            P::check($submit($child,'install',['import_demo'=>'yes'])->status()===303 && str_contains($get($child),'Private preview'));
            P::check($installedRevision===$service->revision());
            P::check($submit($child,'activation')->status()===303);
            P::check($originalPage===$f->read($c->paths()->contentPath('pages/about-us/meta.json')) && Config::load($r)->site()['homepage']==='real-estate-home');
            P::check($submit($child,'rollback')->status()===303 && $service->revision()===$installedRevision);
            P::check($submit($parent,'rollback')->status()===303 && $service->revision()===$initial);
            echo "Exchange owner demo merge, conflict retention and both rollbacks verified\n";
        }
        if ($scenario==='empty') {
            $post=['csrf_token'=>$csrf->token(),'confirm'=>'yes','delivery'=>'sample','step'=>'preflight','revision'=>$initial];
            $submit=fn($params)=>new Request('POST','/admin/themes/delivery',[],$params,[]);
            $editor=new Batoi\Press\Admin\DeliveryController($c,$csrf,['role'=>'editor','username'=>'tester']);
            P::check($editor->submit($submit($post))->status()===403);
            P::check(str_contains($admin->panel(),'Review in Admin') && $admin->submit($submit($post))->status()===302,'admin review');
            $adminId=basename(dirname(glob($service->root.'/admin-*/record.json')[0]));
            $post['delivery']=$adminId;
            foreach (['install','preview','activation','rollback'] as $operation) {
                $post['step']=$operation;
                $post['revision']=$service->revision();
                $post+=['mode'=>'theme','import_demo'=>'yes'];
                P::check($admin->submit($submit($post))->status()===302,'Admin '.$operation);
                P::check(session_status()!==PHP_SESSION_ACTIVE,"Session lock retained");
            }
            P::check($service->revision()===$initial);
            echo "Owner Admin lifecycle restored. Editor denied.\n";
        }
        $pop=$scenario==='populated';
        if ($pop) P::check(in_array('/assets/images/real-estate-1-2-0/hero.webp',$service->record('sample')['review']['map'],true)===false);
        $delivery['a_content_json']=P::json(Platform::choice($report,['confirm_changes'=>'yes','content_mode'=>($pop||$only)?'theme':'sample','examples'=>$pop?$report['missing']:[],'homepage'=>($pop||$only)?'':'yes','branding'=>$only?'':'yes','menus'=>($pop||$only)?'':'yes']));
        echo $report['site_state']."\n";
    }
    if ($stage==='preview') P::check((new App($r))->handle(new Request('GET','/theme-preview/sample'.($scenario==='theme'?'/blog':''),[],[],[]))->status()===404);
    if ($stage==='preview') {
        $_COOKIE['batoi_press_session']=session_id();
        $preview=(new App($r))->handle(new Request('GET','/theme-preview/sample'.($scenario==='theme'?'/blog':''),[],[],[]));
        P::check($preview->status()===200 && str_contains($preview->content(),$mount.'/theme-preview/sample/theme-assets/') && str_contains($preview->headers()['Cache-Control'],'no-store'),'private preview');
        $sandbox=$preview->headers()['Content-Security-Policy']??'';
        P::check(str_contains($sandbox,'sandbox allow-scripts allow-same-origin') && str_contains($sandbox,'category=preview')
            && ($preview->cspContext()['theme']??'')===$package['theme']['slug']
            && (new Batoi\Press\Security\CspManager($c->paths()))->summary(true)['theme']==='default','preview is bound to the staged candidate and leaves live policy unchanged');
        $icon=Config::load($service->root.'/sample/site')->site()['favicon'];
        P::check((Config::load($r)->site()['favicon']??null)===($c->site()['favicon']??null) && str_contains($preview->content(),$mount.'/theme-preview/sample'.$icon),'private favicon');
        P::check((new App($r))->handle(new Request('GET','/theme-preview/sample'.$icon,[],[],[]))->status()===200);
        $asset='/theme-preview/sample/theme-assets/'.$package['theme']['slug'].'/css/theme.css';
        P::check((new App($r))->handle(new Request('GET',$asset,[],[],[]))->status()===200);
        P::check((new App($r))->handle(new Request('GET',$asset,['token'=>'bad'],[],[]))->status()===404);
        if ($source==='exchange' && !$only) {
            $archive=(new App($r))->handle(new Request('GET','/theme-preview/sample/journal',[],[],[]));
            P::check(preg_match('~/theme-preview/sample/journal/filter/[a-f0-9]+~',$archive->content(),$links)===1,'category link');
            P::check((new App($r))->handle(new Request('GET',$links[0],[],[],[]))->status()===200,'category page');
        }
        unset($_COOKIE['batoi_press_session']);
    }
    if ($stage==='activation') {
        $live=Config::load($r);
        $activePolicy=(new Batoi\Press\Security\CspManager($live->paths()))->summary();
        P::check($activePolicy['ok'] && $activePolicy['theme']===$package['theme']['slug'],'active delivery policy');
        $icon=$live->site()['favicon'];
        $file=$source==='exchange'?'avenor-site-icon.png':'logo.png';
        $page=S::render($live,$scenario==='theme'?'/blog':'/')->content();
        P::check(substr_count($page,'rel="icon"')===1 && str_contains($page,'rel="icon" href="'.$mount.$icon.'"'),'single public favicon');
        P::check(S::render($live,'/favicon.ico')->headers()['Location']===$mount.$icon,'mounted favicon redirect');
        $managed=$live->site()['theme_favicons'][$live->site()['theme']];
        $iconBytes=$f->read($live->paths()->contentPath(substr($managed,1)));
        if ($scenario==='no-icon') P::check(str_ends_with($managed,'.svg') && str_contains($iconBytes,'</text>'),'theme initial fallback');
        else P::check($iconBytes===$files['media/'.$file],'verified icon bytes');
        P::check($icon===($pop?'/assets/images/site/customer.png':$managed),'owner favicon precedence');
        P::check((new Batoi\Press\Core\BrandAssetManager($live->paths()))->branding($live->site())['favicon_url']===$icon,'Admin favicon');
        if ($pop) P::check($managed!=='/assets/images/real-estate-1-2-0/avenor-site-icon.png','existing icon collision');
        if ($only) P::check(count(glob(dirname($live->paths()->contentPath(substr($icon,1))).'/*'))===1,'theme only imported example media');
    }
    if ($stage==='activation' && $scenario==='theme') {
        $slug=$live->site()['theme'];
        $parent=$service->record('sample');
        $revision=$service->revision();
        $ownerAdmin=new Batoi\Press\Admin\DeliveryController($live,$csrf,$user);
        $submit=fn($params)=>new Request('POST','/admin/themes/delivery',[],$params,[]);
        $post=['csrf_token'=>$csrf->token(),'confirm'=>'yes','delivery'=>'sample','step'=>'demo','revision'=>$revision];
        rejected(fn()=>$service->startDemo('sample','owner:tester',$initial));
        P::check($ownerAdmin->submit($submit($post))->status()===303,'start demo');
        $id=basename(dirname(glob($service->root.'/demo-*/record.json')[0]));
        P::check(str_contains($ownerAdmin->panel(),'Import demo content and complete design'));
        $post['delivery']=$id;
        foreach (['install','preview','activation','rollback'] as $operation) {
            $post['step']=$operation;
            $post['revision']=$service->revision();
            $post+=['mode'=>'theme','import_demo'=>'yes'];
            P::check($ownerAdmin->submit($submit($post))->status()===302,'Demo '.$operation);
            if ($operation==='preview') P::check($service->revision()===$revision,'preview changed site');
            if ($operation==='activation') {
                $demo=Config::load($r);
                P::check($demo->site()['homepage']==='real-estate-home' && count(glob($demo->paths()->contentPath('pages/*/meta.json')))===5);
                P::check(count(glob($demo->paths()->contentPath('collections/*.json')))===15);
                P::check(S::render($demo,'/')->status()===200);
            }
        }
        P::check($service->revision()===$revision && $service->record('sample')===$parent,'demo rollback');
        echo "Verified independent demo import and rollback\n";
    }
    if ($stage==='activation' && in_array($scenario,['switch','switch-connect'],true)) {
        if ($scenario==='switch-connect') {
            // Model the owner-bound record retained after a direct Exchange activation.
            $record=$service->record('sample');
            $record['scope']['site_uid']=$binding['installation_id'];
            $record['connect']=$record['scope']+$binding;
            $record['actor']='owner:tester';
            $f->writeJson($service->root.'/sample/record.json',$record);
            P::check(rename($service->root.'/sample',$service->root.'/connect-example'));
        }
        $slug=$package['theme']['slug'];
        $controller=fn($who)=>new Batoi\Press\Admin\ThemeTemplateController(Config::load($r),$f,$csrf,new Batoi\Press\Core\AuditLog($c->paths(),$f),$who);
        $activate=fn($target)=>new Request('POST','/admin/themes/activate',[],['theme'=>$target,'csrf_token'=>$csrf->token()],[]);
        $action='name="theme" value="'.$slug.'"';
        $customize=fn($params=[])=>new Request($params?'POST':'GET','/admin/themes/customize',['theme'=>$slug],$params,[]);
        $owner=$controller($user);
        $body=$owner->customize($customize())->content();
        P::check(str_contains($body,'Review demo content') && str_contains($body,'/admin/pages/edit/real-estate-home') && str_contains($body,'estate-brand'),'theme inventory');
        P::check($controller(['role'=>'editor','username'=>'other'])->customize($customize())->status()===403);
        P::check($owner->customize($customize(['action'=>'reset']))->status()===400);
        $pageEditor=(new App($r))->handle(new Request('GET','/admin/pages/edit/real-estate-home',[],[],[]));
        P::check($pageEditor->status()===200 && str_contains($pageEditor->content(),'estate-slides') && str_contains($pageEditor->content(),'estate-home&amp;action=record'),'homepage sections');
        $regions=new Batoi\Press\Core\PageRegions($live->paths());
        $layout=fn()=>$regions->themeLayout($slug);
        $rev=fn()=>Batoi\Press\Application\ContentRevision::for($regions->library());
        $header=$regions->save(['kind'=>'header','name'=>'Local','title'=>'Local masthead'],$rev());
        $footer=$regions->save(['kind'=>'footer','name'=>'Local','description'=>'Local footer'],$rev());
        $fields=['csrf_token'=>$csrf->token(),'header_variant'=>$header,'footer_variant'=>$footer,'revision'=>$layout()['revision']];
        $preview=$owner->customize($customize(['action'=>'preview']+$fields));
        P::check($preview->status()===200 && str_contains($preview->content(),'Local masthead') && str_contains($preview->content(),'Local footer'),'layout preview');
        P::check(!str_contains(S::render($live,'/')->content(),'Local masthead'),'preview changed live');
        P::check($owner->customize($customize(['action'=>'save','header_variant'=>$footer]+$fields))->status()===409,'wrong region kind');
        P::check($owner->customize($customize(['action'=>'save']+$fields))->status()===303,'save layout');
        P::check($owner->customize($customize(['action'=>'reset']+$fields))->status()===409,'stale layout');
        P::check(str_contains(S::render($live,'/')->content(),'Local masthead') && str_contains(S::render($live,'/media')->content(),'Local footer'));
        foreach (['/', '/media'] as $route) {
            $rendered=S::render($live,$route)->content();
            P::check(substr_count($rendered,'/assets/uif/uif.iife.js')===1 && substr_count($rendered,'/assets/uif/uif.js')===1,'custom layout lost UIF');
        }
        P::check($regions->replacements(['footer_variant'=>'hidden'],$layout()['current'])['footer']==='');
        $update=fn($options)=>$owner->customize($customize($options+['revision'=>$layout()['revision']]+$fields));
        P::check($update(['action'=>'reset'])->status()===303 && !str_contains(S::render($live,'/')->content(),'Local masthead'));
        P::check($update(['action'=>'restore','version'=>array_key_first($layout()['history'])])->status()===303);
        echo "Verified theme customization, editor links, preview, history and permissions\n";
        $before=S::inventory($c->paths());
        P::check($controller($user)->activate($activate('default'))->status()===302,'Switch to Versatile');
        $owner=$controller($user);
        $page=$owner->themes()->content();
        $inactivePreview=$owner->preview($slug, 'home');
        P::check($inactivePreview->status()===200 && str_contains($inactivePreview->content(),'Featured homes'),'inactive Real Estate homepage preview');
        P::check(str_contains($page,$action) && str_contains($page,$slug.' · Installed inactive'),'Missing reactivation action or stale status');
        P::check(str_contains($page,'name="import_demo"') && str_contains($page,'/admin/themes/customize?theme='.$slug));
        $withDemo=$owner->activate(new Request('POST','/admin/themes/activate',[],['theme'=>$slug,'import_demo'=>'yes','csrf_token'=>$csrf->token()],[]));
        P::check($withDemo->status()===303 && str_contains($withDemo->headers()['Location'],'demo=1') && Config::load($r)->site()['theme']==='default','review required before demo activation');
        P::check($controller(['role'=>'admin','username'=>'other'])->activate($activate($slug))->status()!==302);
        if ($scenario==='switch-connect') {
            P::check($controller(['role'=>'owner','username'=>'other'])->activate($activate($slug))->status()===409);
        }
        P::check($owner->activate(new Request('POST','/admin/themes/activate',[],['theme'=>$slug],[]))->status()===400);
        P::check(!str_contains(S::render(Config::load($r),'/')->content(),'Local masthead'),'layout leaked to Versatile');
        $inactiveEditor=(new App($r))->handle(new Request('GET','/admin/pages/edit/real-estate-home',[],[],[]));
        P::check(str_contains($inactiveEditor->content(),'value="estate-home" selected'),'inactive page template lost');
        $inactive=Config::load($r)->site();
        $manifest=$c->paths()->themePath($slug.'/theme.json');
        $original=$f->read($manifest);
        $f->write($manifest,$original."\n");
        P::check($owner->activate($activate($slug))->status()===409,'Changed theme activated');
        $f->write($manifest,$original);
        P::check(Config::load($r)->site()===$inactive);
        P::check($owner->activate($activate($slug))->status()===302,'Reactivate delivered theme');
        P::check(Config::load($r)->site()['theme']===$slug && !str_contains($controller($user)->themes()->content(),$action));
        P::check(!isset($inactive['favicon']),'Inactive theme favicon leaked');
        $inactive['theme']=$slug;
        $inactive['favicon']=$icon;
        P::check(Config::load($r)->site()===$inactive,'Reactivation changed site settings');
        P::check(str_contains(S::render(Config::load($r),'/')->content(),'Local masthead'),'layout lost on reactivation');
        $after=S::inventory($c->paths());
        unset($before['config/site.json'],$after['config/site.json']);
        P::check($before===$after,'Reactivation rewrote delivered files');
        echo "Switched to Versatile and reactivated verified theme without reinstalling\n";
        break;
    }
    if ($stage==='activation') {
        if ($only) P::check(!glob($c->paths()->contentPath('collections/*.json')));
        if ($source==='exchange' && !$only) {
            $path=$c->paths();
            P::check(count((new Batoi\Press\Core\AssetManager($path))->all())>=10);
            $collections=glob($path->contentPath('collections/estate-*.json'));
            $rows=0;
            foreach ($collections as $file) $rows+=count($f->readJson($file)['published']['rows']);
            P::check(count($collections)===15 && $rows===43 && count(glob($path->contentPath('assets/images/real-estate-1-2-0/*.webp')))===($pop?9:8));
            if (!$pop) P::check(array_column($f->readJson($path->contentPath('menus/estate.json'))['items'],'label')===['Home','About','Services','Media','Blog','Contact']);
            foreach ($package['starter']['pages'] as $page) {
                $meta=$f->readJson($path->contentPath('pages/'.$page['slug'].'/meta.json'));
                P::check($meta['template']===$page['template'] && $meta['seo_description']===$page['metadata']['seo_description']);
            }
            $live=Config::load($r);
            P::check(str_contains(S::render($live,'/contact')->content(),'<iframe')===($scenario==='standard'),'Maps opt-in');
            $repo=new Batoi\Press\Content\CollectionRepository($path);
            $doc=$repo->get('estate-gallery');
            $gallery=$path->contentPath('collections/estate-gallery.json');
            $original=$f->read($gallery);
            $id=array_key_first($doc['records']);
            $values=$doc['records'][$id]['values'];
            $values['image']='/assets/images/real-estate-1-2-0/garden.webp';
            $values['position']='99';
            $values['title']='Edited gallery sample';
            $doc=$repo->saveRecord('estate-gallery',$doc['revision'],$id,$values);
            $doc=$repo->publish('estate-gallery',$doc['revision']);
            $html=S::render($live,'/media')->content();
            P::check(strpos($html,'Edited gallery sample')>strpos($html,'Pacific House'));
            $doc=$repo->archive('estate-gallery',$doc['revision'],$id,true);
            $repo->publish('estate-gallery',$doc['revision']);
            P::check(!str_contains(S::render($live,'/media')->content(),'Edited gallery sample'));
            $attempt=['operation'=>'theme.package.rollback','expected_revision'=>$service->revision()]+$data;
            try { $service->execute($attempt,'studio:client'); throw new RuntimeException('Edited record replaced'); }
            catch (RuntimeException $error) { P::check($error->getMessage()==='conflict'); }
            P::check($f->read($gallery)!==$original && !is_file($service->root.'/pending.json'));
            $f->write($gallery,$original);
            echo "Native content, menu selection, gallery edit, reorder, publish and hide verified\n";
        }
        foreach ($files as $file=>$value) if (str_starts_with($file,'theme/')) P::check(hash_file('sha256',$c->paths()->themePath($package['theme']['slug'].'/'.substr($file,6)))===hash('sha256',$value));
        if ($scenario==='populated') {
            $f->write($path->contentPath('assets/images/after.txt'),'later upload');
            $profile['a_remote_revision']=$delivery['a_expected_revision']=$service->revision();
        }
    } elseif ($scenario==='populated' && $stage==='rollback') {
        P::check($f->read($c->paths()->contentPath('assets/images/after.txt'))==='later upload');
        P::check($f->read($c->paths()->contentPath('assets/images/real-estate-1-2-0/hero.webp'))==='customer file');
        echo "Independent later upload and existing collision preserved\n";
    } else P::check($initial===$service->revision());
    if ($stage==='rollback') P::check((new Batoi\Press\Security\CspManager($c->paths()))->summary()['theme']==='default','policy restored with previous theme');
    P::check(S::inventory($independent->paths())===$control);
    echo "$stage ".$delivery['a_delivery_status']."\n";
}
