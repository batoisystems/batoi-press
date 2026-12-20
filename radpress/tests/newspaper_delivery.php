<?php
declare(strict_types=1);

use Batoi\Press\Application\{DeliverySite,HealthIdentity,ThemeDelivery};
use Batoi\Press\Core\{App,Config,DeliveryPackage as Package,FileStore,Request,ThemeInstaller,UifThemeKit};
use Batoi\Press\Security\Session;

if (PHP_SAPI!=='cli') exit(1);
ob_start();
require dirname(__DIR__).'/autoload.php';
foreach (['url','esc','date'] as $helper) require dirname(__DIR__)."/helpers/$helper.php";

function newspaperDenied(callable $work): void
{
    try { $work(); } catch (RuntimeException) { return; }
    throw new RuntimeException('Expected a delivery refusal');
}

$pins=Package::pins();
Package::check(isset($pins['newspaper']['theme/theme.json'],$pins['newspaper']['starter.json'])
    && $pins['newspaper']!==$pins['exchange'] && in_array('collections:newspaper-brand',Package::BRAND_COLLECTIONS,true));
if (!isset($argv[1])) {
    echo "Newspaper inventory present. Supply the reviewed source ZIP for the delivery lifecycle.\n";
    exit;
}

// Sign only the exact local test fixture, using a disposable key and a private test trust store.
$zip=new ZipArchive();
Package::check($zip->open($argv[1],ZipArchive::RDONLY)===true);
$files=[];
for ($i=0;$i<$zip->numFiles;$i++) $files[$zip->getNameIndex($i)]=$zip->getFromIndex($i);
Package::check($zip->numFiles===count($files));
$zip->close();
ksort($files,SORT_STRING);
$hashes=array_map(static fn($bytes)=>hash('sha256',$bytes),$files);
Package::check($hashes===$pins['newspaper']);
$keys=sodium_crypto_sign_keypair();
$trust=[];
foreach (['exchange'=>$keys,'generated'=>sodium_crypto_sign_keypair()] as $source=>$pair) {
    $pk=sodium_crypto_sign_publickey($pair);
    $trust[$source]['fixture-'.$source]=['publisher_uid'=>Package::PUBLISHER,'alg'=>'Ed25519',
        'public_key'=>base64_encode($pk),'sha256'=>hash('sha256',$pk),'active'=>true];
}
$store=new FileStore();
$version=$store->readJson(dirname(__DIR__).'/config/update.json')['current_version'];
$meta=['source'=>'exchange','publisher_uid'=>Package::PUBLISHER,'slug'=>'newspaper','version'=>'1.0.0',
    'press'=>$version,'kit'=>UifThemeKit::VERSION,'uif'=>'4.2.0','checks'=>array_fill_keys(
        explode(' ','uif templates links responsive accessibility media block reference rights target admin maps content mobile desktop approval'),true)];
$root=sys_get_temp_dir().'/newspaper-delivery-'.bin2hex(random_bytes(8));
mkdir($root,0700);
$sign=static function(array $meta,array $files) use ($keys,$root): string {
    $hashes=array_map(static fn($bytes)=>hash('sha256',$bytes),$files);
    $manifest=Package::json(['schema'=>'batoi.press.package/2','kid'=>'fixture-exchange','alg'=>'Ed25519','meta'=>$meta,'files'=>$hashes]);
    $archive=$root.'/'.hash('sha256',$manifest).'.zip';
    $zip=new ZipArchive();
    Package::check($zip->open($archive,ZipArchive::CREATE|ZipArchive::EXCL)===true);
    $zip->addFromString('manifest.json',$manifest);
    $zip->addFromString('manifest.sig',base64_encode(sodium_crypto_sign_detached(hash('sha256',$manifest),sodium_crypto_sign_secretkey($keys))));
    foreach ($files as $name=>$bytes) $zip->addFromString($name,$bytes);
    Package::check($zip->close());
    return $archive;
};
$archive=$sign($meta,$files);
$verify=static fn($path)=>Package::verify($path,['source'=>'exchange','artifact_digest'=>hash_file('sha256',$path)],$trust,'https://example.test',$version);
$package=$verify($archive);
$altered=$files;
$altered['starter.json'].="\n";
$incomplete=$meta;
unset($incomplete['checks']['approval']);
foreach ([$sign(['slug'=>'real-estate']+$meta,$files),$sign($incomplete,$files),$sign($meta,$altered)] as $invalid) {
    newspaperDenied(fn()=>$verify($invalid));
}

foreach ([''=>'sample','/site'=>'selected'] as $mount=>$mode) {
    $site="$root/$mode";
    $base='https://example.test'.$mount;
    mkdir("$site/radpress/data",0700,true);
    mkdir("$site/radpress/content");
    foreach (['routes','security','update'] as $name) {
        $store->write("$site/radpress/config/$name.json",$store->read(dirname(__DIR__)."/config/$name.json"));
    }
    $store->writeJson("$site/radpress/config/paths.json",['public_root'=>dirname(__DIR__,2).'/public_html']+$store->readJson(dirname(__DIR__).'/config/paths.json'));
    $store->writeJson("$site/radpress/config/site.json",['base_url'=>$base,'name'=>'Fixture','theme'=>'default']);
    $store->write("$site/radpress/uif/manifest.json",$store->read(dirname(__DIR__).'/uif/manifest.json'));
    $config=Config::load($site);
    $paths=$config->paths();
    (new ThemeInstaller($paths))->copyDirectory(dirname(__DIR__).'/theme/default',$paths->themePath('default'));
    $scope=['workspace_uid'=>'fixture','application_uid'=>'fixture','profile_uid'=>'fixture','site_uid'=>'fixture','environment'=>'sandbox'];
    $store->writeJson($paths->configPath('users.json'),['users'=>[['role'=>'owner','username'=>'fixture']]]);
    $store->writeJson($paths->dataPath('security/theme-connector.json'),$scope+['active'=>true,'trust'=>$trust,'base_url'=>$base,
        'installation_id'=>(new HealthIdentity($paths))->initialize()]);
    $collision='assets/images/newspaper-1-0-0/port.webp';
    if ($mount) $store->write($paths->contentPath($collision),'Keep this file');
    $delivery=new ThemeDelivery($config,$trust);
    $initial=$delivery->revision();
    if (!$mount) {
        $builder=new DeliverySite($config);
        $before=DeliverySite::inventory($paths);
        $review=$builder->review($package,$before);
        $brandOnly=['mode'=>'theme','examples'=>[],'homepage'=>false,'menus'=>false,'branding'=>true];
        $builder->stage("$root/brand",$package,$review,$before,$brandOnly,'owner:fixture');
        Package::check(glob("$root/brand/radpress/content/collections/*.json")===["$root/brand/radpress/content/collections/newspaper-brand.json"]
            && glob("$root/brand/radpress/content/assets/images/newspaper-1-0-0/*")===["$root/brand/radpress/content/assets/images/newspaper-1-0-0/meridian.png"]);
    }
    $payload=$scope+['delivery_uid'=>'demo','source'=>'exchange','source_uid'=>'fixture','artifact_digest'=>hash_file('sha256',$archive)];
    $app=new App($site);
    $preview=static fn($path,$query=[])=>$app->handle(new Request('GET','/theme-preview/demo'.$path,$query,[],[]));
    $choice=['mode'=>'sample','examples'=>[],'homepage'=>true,'menus'=>true,'branding'=>true];
    foreach (array_keys(ThemeDelivery::STAGES) as $stage) {
        $state=$delivery->record('demo');
        $request=$payload+['operation'=>'theme.package.'.$stage,'expected_revision'=>$delivery->revision(),
            'theme_revision'=>$state['installed']??'','restore_theme_revision'=>$state['previous']??'','backup_digest'=>$state['backup']??'',
            'content_choice'=>Package::json($stage==='preflight'?['mode'=>'inspect']:$choice)];
        $result=$delivery->execute($request,'owner:fixture',$archive);
        if ($stage==='preflight') {
            $report=$result['preflight'];
            Package::check($report['site_state']===($mount?'populated':'empty'));
            if ($mount) {
                $choice['mode']='theme';
                $choice['examples']=array_values(array_diff($report['missing'],Package::BRAND_COLLECTIONS));
            }
        }
        if ($stage==='preview') {
            Package::check($preview('/story-index',['q'=>'Mira'])->status()===404);
            $session=new Session('batoi_press_session',$paths->dataPath('sessions'));
            $session->set('auth_user','fixture');
            $_COOKIE['batoi_press_session']=session_id();
            $prefix=$mount.'/theme-preview/demo';
            $_GET=['q'=>'other'];
            foreach ([
                ['/story-index',['q'=>'Mira Sen','desk'=>'Business','day'=>'2026-12-20'],'2 stories found'],
                ['/story-index',['q'=>'No article matches this'],'0 stories found'],
                ['/story-index',[],'action="'.$prefix.'/story-index"'],
                ['/dispatch',[],$prefix.'/dispatch?category=Business'],
                ['/dispatch',['category'=>'Business','page'=>'1'],$prefix.'/dispatch/new-shipping-lanes'],
                ['/dispatch',['page'=>'2'],'<h1>Latest stories</h1>'],
                ['/reading-list',[],'data-root="'.$prefix.'"'],
            ] as [$path,$query,$text]) {
                $page=$preview($path,$query);
                Package::check($page->status()===200 && str_contains($page->content(),$text),"Preview $path $text");
            }
            Package::check($_GET===['q'=>'other']);
            $_GET=[];
            foreach ([['route'=>'/'],['q'=>['bad']],['plan'=>'student'],['q'=>str_repeat('x',251)]] as $unknown) {
                Package::check($preview('/story-index',$unknown)->status()===404);
            }
            Package::check($preview('/theme-assets/newspaper-1-0-0/css/theme.css',['q'=>'x'])->status()===404);
            session_write_close();
            unset($_COOKIE['batoi_press_session']);
        }
        if ($stage==='activation') {
            Package::check($result['preview_matched'] && count($state['proof'])===21 && isset($state['proof']['/dispatch']));
            Package::check(count(glob($paths->contentPath('collections/newspaper-*.json')))===7);
            if ($mount) Package::check($store->read($paths->contentPath($collision))==='Keep this file');
            $live=Config::load($site);
            $home=DeliverySite::render($live,'/')->content();
            $icon=$state['review']['map']['/assets/images/newspaper/meridian.png'];
            Package::check($live->site()['favicon']===$icon && str_contains($home,'rel="icon" href="'.$mount.$icon.'"'));
            Package::check(DeliverySite::render($live,'/favicon.ico')->headers()['Location']===$mount.$icon);
            Package::check(str_contains($home,$mount.$state['review']['map']['/assets/images/newspaper/port.webp']));
            Package::check(str_contains(DeliverySite::render($live,'/dispatch/new-shipping-lanes')->content(),'<h1>A new trade route redraws the map of global shipping</h1>'));
        }
    }
    Package::check($delivery->revision()===$initial);
}
echo "Newspaper delivery passed for root and mounted sites, reviewed bytes, owner filters, media collisions, activation and rollback.\n";
