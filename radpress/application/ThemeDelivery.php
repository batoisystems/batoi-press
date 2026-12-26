<?php
declare(strict_types=1);
namespace Batoi\Press\Application;

use Batoi\Press\Core\{AuditLog,Config,DeliveryPackage as Package,FileStore,Paths,ThemeInstaller,ThemeManager,UifThemeKit};
use Batoi\Press\Security\CspManager;
use Throwable;

/** Owner and Studio deliveries share a site lock, immutable checkpoints and a recovery journal. */
final class ThemeDelivery
{
    public readonly string $root;
    private Paths $paths;
    private FileStore $files;
    public const STAGES=['preflight'=>'read','install'=>'write','preview'=>'read','activation'=>'admin','rollback'=>'admin'];

    public function __construct(private Config $config, private array $trust, private ?\Closure $checkpoint=null)
    {
        $this->paths=$config->paths();
        $this->files=new FileStore();
        $this->root=$this->paths->dataPath('integrations/theme-delivery');
        Package::check(!is_link($this->root) && !is_link(dirname($this->root)) && !is_link($this->paths->dataPath()));
        if (!is_dir($this->root) && !@mkdir($this->root,0700,true) && !is_dir($this->root)) throw new \RuntimeException('backup_failed');
        Package::check(!str_starts_with(realpath($this->root).'/',rtrim((string)realpath($this->paths->publicPath()),'/').'/') && !is_link($this->root.'/site.lock'));
    }

    // Only the reviewed routes can carry filters and detail links into a private preview.
    private const STORE_FILTERS = ['q','category','brand','size','color','rating','min','max','available','sort','view','pg'];
    private const PREVIEW_QUERY = [
        'association-1-0-0'=>[
            '/events'=>['event','date','category','location','view','month'],
            '/directory'=>['profile','q','type','industry','region','specialty','view'],
            '/membership'=>['plan'],
            '/resources'=>['q','format','topic','access'],
            '/insights'=>['category','page'],
        ],
        'newspaper-1-0-0'=>[
            '/dispatch'=>['category','page'], '/story-index'=>['q','desk','day'],
        ],
        'e-commerce-1-0-0'=>[
            '/store'=>self::STORE_FILTERS, '/men'=>self::STORE_FILTERS, '/women'=>self::STORE_FILTERS,
            '/packs'=>self::STORE_FILTERS, '/footwear'=>self::STORE_FILTERS, '/sale'=>self::STORE_FILTERS,
            '/new-arrivals'=>self::STORE_FILTERS,
            '/item'=>['sku'], '/account'=>['tab'], '/track'=>['order'], '/fieldnotes'=>['category','page'],
        ],
    ];

    public static function preview(Config $config,\Batoi\Press\Core\Request $request): \Batoi\Press\Core\Response
    {
        Package::check($request->method==='GET' && preg_match('~^/theme-preview/([^/]+)(/.*)?$~D',$request->path,$parts));
        $id=self::id($parts[1]);
        $path=$parts[2]??'/';
        $security=$config->security();
        $name=$security['session_name']??'batoi_press_session';
        Package::check(isset($_COOKIE[$name]));
        $session=new \Batoi\Press\Security\Session($name,$config->paths()->dataPath('sessions'),
            max(60,$security['session']['idle_seconds']??1800),max(300,$security['session']['absolute_seconds']??43200));
        $user=(new \Batoi\Press\Security\Auth($config->paths(),$session,new FileStore()))->user();
        Package::check(($user['role']??'')==='owner');
        $delivery=new self($config,[]);
        $state=$delivery->record($id);
        Package::check(($state['stage']??'')==='preview');
        $query=$request->query;
        $allowed=self::PREVIEW_QUERY[$state['slug']]??[];
        if ($query) {
            Package::check(isset($allowed[$path]) && !array_diff(array_keys($query),$allowed[$path]));
            foreach ($query as $value) {
                Package::check(is_string($value) && strlen($value)<=250 && !preg_match('/[\x00-\x1f\x7f]/',$value));
            }
        }
        $binding=$delivery->verifiedBinding($state);
        if (str_starts_with($state['actor'],'owner:')) Package::check($state['actor']==='owner:'.$user['username']);
        // Asset requests never invoke a theme or fall through to its PHP 404 layout.
        if (str_starts_with($path,'/theme-assets/') || str_starts_with($path,'/assets/images/')) {
            $prefix='/theme-assets/'.$state['slug'].'/';
            Package::check(preg_match('~^/[a-zA-Z0-9_./-]+$~D',$path) && !str_contains($path,'..'));
            $key=str_starts_with($path,$prefix)
                ? 'theme/'.$state['slug'].'/assets/'.substr($path,strlen($prefix))
                : 'content'.$path;
            Package::check(isset($state['after'][$key]) && hash_equals($state['seal'],$delivery->seal($state['after'])));
            $file=$delivery->root.'/'.$id.'/site/radpress/'.$key;
            Package::check(is_file($file) && hash_file('sha256',$file)===$state['after'][$key]);
            return \Batoi\Press\Core\AssetResponse::make($file,$request,$config->site());
        }
        Package::verify($delivery->root.'/'.$id.'/package.zip',$state['scope'],$binding['trust'],$binding['base_url'],$config->update()['current_version']);
        $site=Config::load($delivery->root.'/'.$id.'/site');
        Package::check($delivery->seal(DeliverySite::inventory($site->paths()))===$state['seal']);
        if (preg_match('~^(/(?:blog|journal))/filter/([a-f0-9]{2,512})$~D',$path,$filter)) {
            $path=$filter[1];
            parse_str((string)hex2bin($filter[2]),$query);
            Package::check(!array_diff_key($query,['category'=>true,'page'=>true]) && !array_filter($query,'is_array'));
        }
        Package::check(in_array($path,$state['routes'],true));
        $response=DeliverySite::render($site,$path,$query);
        $base=rtrim($config->site()['base_url'],'/');
        $mount=(string)parse_url($base,PHP_URL_PATH);
        $html=preg_replace_callback('~\b(href|src|action)="([^"]*)"~',static function($m) use ($mount,$base,$id,$state,$allowed) {
            if ($m[1]==='action' && !$allowed) return $m[0];
            $url=$m[2];
            if ($url===$mount || $url===$base) $url='/';
            elseif (str_starts_with($url,$base.'/')) $url=substr($url,strlen($base));
            elseif (str_starts_with($url,$mount.'/')) $url=substr($url,strlen($mount));
            else return $m[0];
            [$url,$fragment]=array_pad(explode('#',$url,2),2,'');
            [$path,$search]=array_pad(explode('?',$url,2),2,'');
            if (!in_array($path,$state['routes'],true) && !preg_match('~^/(theme-assets|assets/images)/~',$path)) return $m[0];
            if ($search!=='' && isset($allowed[$path])) {
                $path.='?'.$search;
            } elseif ($search!=='' && in_array($path,['/journal','/blog'],true)) {
                $path.='/filter/'.bin2hex(html_entity_decode($search,ENT_QUOTES|ENT_HTML5,'UTF-8'));
            }
            return $m[1].'="'.$mount.'/theme-preview/'.$id.$path.($fragment!==''?'#'.$fragment:'').'"';
        },$response->content());
        if ($state['slug']==='newspaper-1-0-0') {
            // Keep preview bookmarks and reading preferences separate from the active newspaper.
            $html=str_replace('data-root="'.bp_attr($mount ?: '/').'"',
                'data-root="'.bp_attr($mount.'/theme-preview/'.$id).'"',$html);
        }
        if ($state['slug']==='e-commerce-1-0-0') {
            // Scope storefront links, per-tab demo selections and embedded catalog images to this preview.
            $preview=$mount.'/theme-preview/'.$id;
            $html=str_replace('data-base="'.bp_attr($mount).'"','data-base="'.bp_attr($preview).'"',$html);
            $html=preg_replace_callback('~\bdata-products="[^"]*"~',static fn($m)=>str_replace(
                '&quot;'.bp_attr($mount).'/assets/images/','&quot;'.bp_attr($preview).'/assets/images/',$m[0]),$html);
        }
        return $response->withContent($html);
    }

    public function locked(callable $work): mixed
    {
        $lock=fopen($this->root.'/site.lock','c+');
        Package::check($lock && flock($lock,LOCK_EX),'conflict');
        try {
            return (new ThemeManager($this->paths))->change(function () use ($work) {
                $this->recover();
                $this->config=Config::load($this->paths->root());
                return $work();
            });
        } finally { fclose($lock); }
    }

    public function revision(?array $rollback=null): string
    {
        $current=DeliverySite::inventory($this->paths);
        if (isset($rollback['connect'])) return DeliverySite::rollbackRevision($current,$rollback['after']);
        return hash('sha256',Package::json($current));
    }

    public function capabilities(?string $only=null): array
    {
        $version=$this->config->update()['current_version'] ?? '';
        $caps=['press.version'=>$version];
        $manifest=$this->paths->root().'/radpress/uif/manifest.json';
        if (!is_file($manifest)) return $caps;
        $ui=$this->files->readJson($manifest);
        if (($ui['version']??'')!=='4.2.0' || ($ui['runtime']??'')!=='bundled') return $caps;
        foreach (['uif.css','uif.iife.js','uif.js'] as $file) {
            $path=$this->paths->publicPath('assets/uif/'.$file);
            if (!is_file($path) || !filesize($path) || !in_array($file,$ui['files'],true)
                || hash_file('sha256',$path)!==(Package::pins()['uif'][$file]??null)) return $caps;
        }
        $caps['uif.runtime']='4.2.0';
        if (!str_contains($this->files->read(__DIR__.'/../admin/CollectionController.php'),'data-bp-editor-media')
            || !is_file($this->paths->publicPath('assets/js/app.js')) || !function_exists('bp_theme_asset')) return $caps;
        $caps['collections.image_picker']=true;
        if (!class_exists(\DOMDocument::class) || !function_exists('getimagesizefromstring')
            || !is_file(__DIR__.'/theme-delivery.php') || !class_exists(\ZipArchive::class) || !function_exists('sodium_crypto_sign_verify_detached') || !function_exists('curl_init')
            || !function_exists('openssl_verify') || !is_writable($this->root) || !is_writable($this->paths->themePath())
            || !is_writable($this->paths->contentPath()) || version_compare($version,'4.14.1','<') || version_compare($version,'5.0.0','>=')) return $caps;
        foreach (($only===null?['exchange','generated']:[$only]) as $source) {
            $ok=false;
            foreach (array_keys($this->trust[$source]??[]) as $kid) {
                try { Package::key($this->trust,$source,$kid); $ok=true; } catch (Throwable) {}
            }
            if (!$ok) return $caps;
        }
        return $caps+['theme.package'=>'2.0.0','theme.kits'=>UifThemeKit::SUPPORTED];
    }

    public static function choice(string $raw): array
    {
        $choice=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        Package::check(is_array($choice) && count($choice)===5 && in_array($choice['mode']??'',['theme','sample'],true)
            && is_array($choice['examples']??null) && array_is_list($choice['examples']) && count($choice['examples'])<=200
            && !array_filter($choice['examples'],static fn($id)=>!is_string($id) || !preg_match('~^[a-z0-9][a-z0-9:._/-]{0,95}$~D',$id))
            && count(array_unique($choice['examples']))===count($choice['examples']));
        foreach (['homepage','menus','branding'] as $flag) Package::check(is_bool($choice[$flag]??null));
        return $choice;
    }

    public static function id(string $id): string
    {
        Package::check((bool)preg_match('/^[a-zA-Z0-9_-]{1,96}$/D',$id));
        return $id;
    }

    public function record(string $id): array
    {
        $path=$this->root.'/'.self::id($id).'/record.json';
        return is_file($path)?$this->files->readJson($path):[];
    }

    /** Switching back selects only the installed files. Never replay a delivery or its sample data. */
    public function canReactivate(string $slug, string $username): bool
    {
        return $this->installedDelivery($slug, $username) !== null;
    }

    public function installedDelivery(string $slug, string $username): ?string
    {
        $directory = $this->paths->themePath($slug);
        if ($username === '' || is_file($directory.'/'.ThemeInstaller::RECEIPT) || !is_file($this->root.'/backup.key')) return null;
        $installed = null;
        foreach (glob($this->root.'/*/record.json') ?: [] as $file) {
            try {
                $record = $this->record(basename(dirname($file)));
                if (isset($record['demo_parent']) || ($record['stage'] ?? '') !== 'activation' || ($record['slug'] ?? '') !== $slug) continue;
                $actor = $record['actor'] ?? '';
                if ($actor !== 'owner:'.$username && !str_starts_with($actor, 'studio:')) continue;
                if (!isset($record['seal'], $record['after']) || !is_array($record['after'])) continue;
                $expected = [];
                $prefix = 'theme/'.$slug.'/';
                foreach ($record['after'] as $path => $hash) {
                    if (str_starts_with($path, $prefix)) $expected[substr($path, strlen($prefix))] = $hash;
                }
                $installed ??= ThemeInstaller::inventory($directory);
                if (!$expected || $installed !== $expected || !hash_equals($record['seal'], $this->seal($record['after']))) continue;
                $this->verifiedBinding($record);
                return basename(dirname($file));
            } catch (Throwable) {
                // Unreadable or obsolete history cannot authorize a switch.
                continue;
            }
        }
        return null;
    }

    /** A separate owner review preserves Studio history and the original rollback point. */
    public function startDemo(string $parent, string $actor, string $revision): string
    {
        return $this->locked(function () use ($parent, $actor, $revision) {
            $record = $this->record($parent);
            Package::check($record && str_starts_with($actor, 'owner:')
                && $this->installedDelivery($record['slug'], substr($actor, 6)) === $parent, 'conflict');
            $binding = $this->verifiedBinding($record);
            $id = (isset($record['connect']) ? 'connect-' : '') . 'demo-' . bin2hex(random_bytes(12));
            $request = $record['scope'] + [
                'operation'=>'theme.package.preflight', 'delivery_uid'=>$id, 'expected_revision'=>$revision,
                'theme_revision'=>'', 'restore_theme_revision'=>'', 'backup_digest'=>'', 'content_choice'=>'{"mode":"inspect"}',
            ];
            $service = new self($this->config, $binding['trust']);
            $service->apply($request, $actor, $this->root.'/'.$parent.'/package.zip', $record['connect'] ?? null, $parent);
            (new AuditLog($this->paths, $this->files))->record($actor, 'theme.demo.review', $id);
            return $id;
        });
    }

    private function verifiedBinding(array $state): array
    {
        $config=$this->config;
        $binding=isset($state['connect'])?PressConnect::binding($config,$state):(new FileStore())->readJson($config->paths()->dataPath('security/theme-connector.json'));
        Package::check(($binding['active']??false)===true && ($binding['installation_id']??'')===(new HealthIdentity($config->paths()))->current()
            && $binding['base_url']===HealthIdentity::base($config->site()));
        foreach (['workspace_uid','application_uid','profile_uid','site_uid','environment'] as $key) Package::check($binding[$key]===$state['scope'][$key]);
        Package::key($binding['trust'],$state['scope']['source'],$state['manifest']['kid']);
        return $binding;
    }

    private function seal(array $inventory): string
    {
        $key=$this->root.'/backup.key';
        Package::check(!is_link($key),'backup_failed');
        if (!file_exists($key)) {
            $this->files->write($key,random_bytes(32));
            chmod($key,0600);
        }
        return hash_hmac('sha256',Package::json($inventory),$this->files->read($key));
    }

    private function backup(string $dir,array $before): string
    {
        foreach ($before as $key=>$digest) {
            $this->files->write("$dir/backup/$key",$this->files->read(DeliverySite::path($this->paths,$key)));
            Package::check(hash_file('sha256',"$dir/backup/$key")===$digest,'backup_failed');
        }
        return $this->seal($before);
    }

    private function restore(string $dir,array $state,bool $forward): void
    {
        Package::check(hash_equals($state['backup'],$this->seal($state['before'])) && hash_equals($state['seal'],$this->seal($state['after'])),'backup_failed');
        $staged=Config::load($dir.'/site')->paths();
        $writes=[];
        foreach ($state['after'] as $key=>$new) {
            $old=$state['before'][$key]??null;
            if ($new===$old) continue;
            $path=DeliverySite::path($this->paths,$key);
            $current=is_file($path)?hash_file('sha256',$path):null;
            $wanted=$forward?$new:$old;
            if ($current===$wanted) continue;
            Package::check($current===($forward?$old:$new),'conflict');
            $src=$forward?DeliverySite::path($staged,$key):"$dir/backup/$key";
            if ($wanted!==null) Package::check(is_file($src) && hash_file('sha256',$src)===$wanted,'backup_failed');
            $writes[$key]=[$path,$wanted===null?null:$src];
        }
        // The site settings select the theme only after all dependencies are in place.
        if ($forward && isset($writes['config/site.json'])) {
            $last=$writes['config/site.json'];
            unset($writes['config/site.json']);
            $writes['config/site.json']=$last;
        }
        foreach ($writes as $key=>[$path,$src]) {
            if ($src===null) {
                Package::check(unlink($path),'backup_failed');
                $parent=dirname($path);
                while (scandir($parent)===['.','..'] && !in_array($parent,[$this->paths->themePath(),$this->paths->contentPath()],true)) {
                    if (!@rmdir($parent)) break;
                    $parent=dirname($parent);
                }
            } else $this->files->write($path,$this->files->read($src));
            if (str_ends_with($key, '.php') && function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
            if ($forward && $this->checkpoint) ($this->checkpoint)($key);
        }
    }

    public function recover(): void
    {
        $journal=$this->root.'/pending.json';
        if (!is_file($journal)) return;
        $op=$this->files->readJson($journal);
        $state=$this->record($op['id']);
        if ($state['stage']!==$op['stage']) $this->restore($this->root.'/'.$op['id'],$state,$op['stage']==='rollback');
        (new CspManager($this->paths))->invalidate();
        Package::check(unlink($journal),'backup_failed');
    }

    public function execute(array $r,string $actor,?string $archive=null,?array $connect=null): array
    {
        return $this->locked(function() use ($r,$actor,$archive,$connect) {
            $audit=new AuditLog($this->paths,$this->files);
            $id=self::id($r['delivery_uid']);
            try {
                $result=$this->apply($r,$actor,$archive,$connect);
                $audit->record($actor,$r['operation'],$id);
                return $result;
            } catch (Throwable $error) {
                $this->recover();
                $audit->record($actor,$r['operation'],$id,'','failed');
                throw $error;
            }
        });
    }

    private function apply(array $r,string $actor,?string $archive,?array $connect,?string $parent=null): array
    {
        $stage=substr($r['operation'],strlen('theme.package.'));
        $id=self::id($r['delivery_uid']);
        $dir=$this->root.'/'.$id;
        Package::check(!is_link($dir) && !in_array($id,['jobs','site.lock','backup.key','pending.json','worker.lock'],true));
        $state=$this->record($id);
        $fingerprint=hash('sha256',Package::json([$r,$actor]));
        if (($state['fingerprint']??'')===$fingerprint) return $state['result'];
        $next=[''=>'preflight','preflight'=>'install','install'=>'preview','preview'=>'activation','activation'=>'rollback'];
        Package::check(($next[$state['stage']??'']??null)===$stage,'conflict');
        $scope=[];
        foreach (['workspace_uid','application_uid','profile_uid','site_uid','environment','source','source_uid','artifact_digest'] as $field) $scope[$field]=$r[$field];
        Package::check(!$state || ($state['scope']===$scope && $state['actor']===$actor),'conflict');
        $current=DeliverySite::inventory($this->paths);
        $revision=hash('sha256',Package::json($current));
        $reviewed=$stage==='rollback' && isset($state['connect'])
            ? DeliverySite::rollbackRevision($current,$state['after']) : $revision;
        Package::check(hash_equals($reviewed,$r['expected_revision'])
            && (!$state || $stage==='rollback' || $state['revision']===$revision),'revision_changed');
        foreach (['theme_revision'=>'installed','restore_theme_revision'=>'previous','backup_digest'=>'backup'] as $key=>$field) {
            Package::check($r[$key]===($state[$field]??''),'conflict');
        }
        $base=rtrim($this->config->site()['base_url'],'/');
        $service=new DeliverySite($this->config);
        $site=$this->config->site();
        $result=[];
        if ($connect!==null) Package::check($stage==='preflight' && str_starts_with($actor,'owner:'));
        if (isset($state['connect'])) PressConnect::binding($this->config,$state);
        $local=$connect!==null || isset($state['connect']);
        if ($stage!=='rollback') Package::check(isset($this->capabilities($local?$scope['source']:null)['theme.package']));
        if ($stage==='preflight' || $stage==='install') {
            $package=Package::verify($archive,$r,$this->trust,$base,$this->config->update()['current_version']);
            $before=$current;
            $review=$service->review($package,$before,$parent!==null || isset($state['demo_parent']));
            Package::check($review['report']['backup_available'],'backup_failed');
            if ($stage==='preflight') {
                Package::check(json_decode($r['content_choice'],true)===['mode'=>'inspect']);
                $service->inspect($package);
                $state=compact('scope','actor','review')+['manifest'=>$package['manifest'],'slug'=>$package['theme']['slug']];
                $state['demo_homepage']=$package['starter']['homepage'];
                if ($parent!==null) $state['demo_parent']=$parent;
                if ($connect!==null) {
                    $state['connect']=$connect;
                    PressConnect::binding($this->config,$state);
                }
                $this->files->write("$dir/package.zip",$this->files->read($archive));
                $result=['preflight'=>$review['report']];
            } else {
                Package::check($state['review']===$review,'conflict');
                $choice=self::choice($r['content_choice']);
                $backup=$this->backup($dir,$before);
                $work=$dir.'/build-'.bin2hex(random_bytes(8));
                $routes=$service->stage($work,$package,$review,$before,$choice,$actor);
                $preview=Config::load($work);
                (new ThemeManager($this->paths))->requirePolicy($state['slug'], $preview->paths()->themePath($state['slug']), inactive: true);
                $after=DeliverySite::inventory($preview->paths());
                // Theme-only delivery on a standard installation keeps the bundled homepage.
                $fresh=$review['report']['site_state']!=='populated' && ($choice['homepage'] || in_array('/',$routes,true));
                $proof=DeliverySite::evidence($preview,$routes,$fresh?$this->config:null);
                Package::check($revision===$this->revision(),'revision_changed');
                if (is_dir("$dir/site")) rename("$dir/site",$dir.'/interrupted-'.bin2hex(random_bytes(6)));
                Package::check(rename($work,"$dir/site"),'backup_failed');
                $state+=compact('before','after','backup','routes','proof')+['seal'=>$this->seal($after),'choice'=>$r['content_choice'],
                    'installed'=>$state['slug'].'-'.substr($r['artifact_digest'],0,16),'previous'=>$site['theme']??'default'];
                $result=['inactive'=>true,'installed_theme_revision'=>$state['installed'],'previous_theme_revision'=>$state['previous'],'backup_digest'=>$backup];
            }
        } else {
            Package::check($state['choice']===$r['content_choice'],'conflict');
            $preview=Config::load("$dir/site");
            $fresh=$state['review']['report']['site_state']!=='populated'
                && (self::choice($state['choice'])['homepage'] || in_array('/',$state['routes'],true));
            Package::check($this->seal(DeliverySite::inventory($preview->paths()))===$state['seal'],'conflict');
            if ($stage!=='rollback') {
                Package::verify("$dir/package.zip",$r,$this->trust,$base,$this->config->update()['current_version']);
                // Apply the installation's current consent to the exact sealed stage.
                (new ThemeManager($this->paths))->requirePolicy($state['slug'], $preview->paths()->themePath($state['slug']), inactive: $stage === 'preview');
                Package::check(DeliverySite::evidence($preview,$state['routes'],$fresh?$this->config:null)===$state['proof'],'conflict');
            }
            if ($stage==='preview') {
                $entry=in_array('/',$state['routes'],true)?'/':$state['routes'][0];
                $result=['private'=>true,'installed_theme_revision'=>$state['installed'],'preview_url'=>"$base/theme-preview/$id$entry"];
            } else {
                $forward=$stage==='activation';
                $expected=$state['after'];
                if (!$forward) {
                    // A newly reviewed public revision may contain unrelated work. Only undo
                    // delivery-owned files that still match their activated hashes.
                    $expected=$current;
                    foreach (array_diff_assoc($state['after'],$state['before']) as $key=>$digest) {
                        Package::check(($current[$key]??null)===$digest,'conflict');
                        if (isset($state['before'][$key])) $expected[$key]=$state['before'][$key];
                        else unset($expected[$key]);
                    }
                    ksort($expected);
                }
                // Validate every reversal source before the journal can trigger recovery.
                foreach (array_diff_assoc($state['after'],$state['before']) as $key=>$digest) {
                    if (isset($state['before'][$key])) {
                        $file="$dir/backup/$key";
                        Package::check(is_file($file) && hash_file('sha256',$file)===$state['before'][$key],'backup_failed');
                    }
                }
                $this->files->writeJson($this->root.'/pending.json',compact('id','stage'));
                $this->restore($dir,$state,$forward);
                $live=Config::load($this->paths->root());
                Package::check(DeliverySite::inventory($this->paths)===$expected,'conflict');
                Package::check((new ThemeManager($this->paths))->validate($live->site()['theme']??'default')['ok']);
                // The recovery journal still covers publication if the restored policy fails.
                (new ThemeManager($this->paths))->requirePolicy($live->site()['theme'] ?? 'default');
                (new CspManager($this->paths))->invalidate();
                if ($forward) {
                    Package::check(DeliverySite::evidence($live,$state['routes'],$fresh?$live:null)===$state['proof'],'conflict');
                    $result=['active_theme_revision'=>$state['installed'],'preview_matched'=>true];
                } else {
                    $home=\Batoi\Press\Core\Router::homepageSlug($live->site());
                    if (isset($expected['content/pages/'.$home.'/meta.json'])) {
                        Package::check(DeliverySite::render($live,'/')->status()===200,'conflict');
                    }
                    $result=['active_theme_revision'=>$state['previous'],'restored_backup_digest'=>$state['backup']];
                }
                $result['public_verified']=true;
            }
        }
        if (in_array($stage,['install','preview','activation'],true)) $result+=['uif_verified'=>true,'content_verified'=>true,'uif_runtime'=>'4.2.0'];
        $revision=$this->revision();
        $result+=['remote_revision'=>$revision,'evidence_digest'=>hash('sha256',Package::json([$revision,$result,$state['proof']??[]]))];
        if (isset($state['connect']) && in_array($stage,['activation','rollback'],true)) {
            $state['events'][$stage]=time();
        }
        $this->files->writeJson("$dir/record.json",array_replace($state,compact('stage','revision','fingerprint','result')));
        if (is_file($this->root.'/pending.json')) unlink($this->root.'/pending.json');
        return $result;
    }
}
