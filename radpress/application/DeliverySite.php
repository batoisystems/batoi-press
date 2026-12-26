<?php
declare(strict_types=1);
namespace Batoi\Press\Application;

use Batoi\Press\Content\{CollectionRepository,CollectionSchema,MenuRepository,PageRepository,PostRepository};
use Batoi\Press\Core\{AssetManager,BrandAssetManager,Config,DeliveryPackage as Package,FileStore,HtmlContent,Paths,Request,Response,Router,Theme,ThemeCompatibilityInspector,ThemeInstaller,ThemeManager};
use Batoi\Press\Security\SecurityHeaders;
use ZipArchive;

/** Build the proposed website away from public storage. No package hooks. */
final class DeliverySite
{
    public function __construct(private Config $config, private FileStore $files = new FileStore()) {}

    public static function inventory(Paths $paths): array
    {
        $all=[];
        foreach (['content'=>$paths->contentPath(),'theme'=>$paths->themePath()] as $group=>$root) {
            if (!is_dir($root)) continue;
            foreach (ThemeInstaller::inventory($root) as $file=>$digest) {
                if (str_ends_with($file,'.lock') || in_array(basename($file),['.gitkeep','.htaccess','.DS_Store'],true)) continue;
                $all["$group/$file"]=$digest;
            }
        }
        foreach (['site','routes','integrations','update'] as $name) {
            $file=$paths->configPath("$name.json");
            Package::check(!is_link($file));
            if (is_file($file)) $all["config/$name.json"]=hash_file('sha256',$file);
        }
        ksort($all);
        return $all;
    }

    private const VARIANT='~^content/assets/images/derived/([a-f0-9]{64})-[1-9][0-9]{0,3}\.(?:webp|avif)$~D';

    /** Ignore new responsive copies of unchanged originals only for the
     * rollback decision. Keep them in backups and the final inventory. */
    public static function rollbackRevision(array $current,array $activated): string
    {
        $originals=[];
        foreach ($activated as $path=>$hash) {
            if (str_starts_with($path,'content/assets/images/') && ($current[$path]??null)===$hash) $originals[$hash]=true;
        }
        foreach (array_diff_key($current,$activated) as $path=>$hash) {
            if (preg_match(self::VARIANT,$path,$match) && isset($originals[$match[1]])) unset($current[$path]);
        }
        return hash('sha256',Package::json($current));
    }

    public static function path(Paths $paths,string $key): string
    {
        [$group,$name]=explode('/',$key,2);
        Package::check(in_array($group,['content','theme','config'],true) && !preg_match('~(^|/)\.\.?(/|$)|[\\\\\x00]~',$name));
        $target=$paths->get($group);
        foreach (explode('/',$name) as $part) {
            $target.='/'.$part;
            Package::check(!is_link($target),'conflict');
        }
        return $target;
    }

    public static function contentState(array $content): string
    {
        if (!$content) return 'empty';
        $pins = Package::pins();
        // Upgrades preserve the original homepage. Match complete sets so a partial edit stays protected.
        if ($content === $pins['seed'] || $content === array_replace($pins['seed'], $pins['seed_home_4_20'])) {
            return 'standard';
        }
        return 'populated';
    }

    public function review(array $package,array $before,bool $installed=false): array
    {
        $starter=$package['starter'];
        $slug=$package['theme']['slug'];
        $content=[];
        foreach ($before as $key=>$digest) if (str_starts_with($key,'content/') && !preg_match(self::VARIANT,$key)) {
            $content[substr($key,8)]=$digest;
        }
        $site_state=self::contentState($content);
        $paths=$this->config->paths();
        Package::check(!is_link($paths->themePath($slug)), 'conflict');
        if ($installed) {
            $expected = [];
            foreach ($package['files'] as $name => $bytes) {
                if (str_starts_with($name, 'theme/')) $expected[substr($name, 6)] = hash('sha256', $bytes);
            }
            ksort($expected);
            Package::check($expected && ThemeInstaller::inventory($paths->themePath($slug)) === $expected, 'conflict');
        } else {
            Package::check(!file_exists($paths->themePath($slug)), 'conflict');
        }
        $archive=Package::EXCHANGE_THEMES[$slug]['archive']??'journal';
        $targets=$missing=$conflicts=$mappings=[];
        foreach (['pages','posts'] as $type) foreach ($starter[$type] as $item) {
            $id=$item['slug'];
            Package::check(is_string($id) && preg_match('/^[a-z0-9][a-z0-9-]{0,78}$/D',$id) && $item['status']==='published'
                && !isset($targets["$type:$id"]) && is_array($item['metadata']) && trim($item['title'])!=='');
            if ($type==='pages') {
                Package::check(isset($package['theme']['page_templates'][$item['template']]) && $item['body']===''
                    && !Router::shadowsPage('/'.$id,[$archive,'blog']) && !file_exists($paths->publicPath($id)));
            } else Package::check($item['type']===$archive && !file_exists($paths->contentPath('pages/'.$archive)));
            $targets["$type:$id"]="$type/$id/meta.json";
        }
        Package::check(isset($targets['pages:'.$starter['homepage']]));
        foreach ($starter['collections'] as $id=>$schema) {
            Package::check(CollectionSchema::key($id) && is_array($schema['rows']));
            $fields=CollectionSchema::fields($schema['fields']);
            foreach ($schema['rows'] as $row) CollectionSchema::row($fields,$row);
            $targets["collections:$id"]="collections/$id.json";
        }
        foreach ($starter['menus'] as $id=>$items) {
            Package::check(CollectionSchema::key($id) && isset($package['theme']['menu_locations'][$id]));
            foreach ($items as $entry) Package::check(is_string($entry['label']) && is_bool($entry['enabled'])
                && preg_match('~^/(?!/)[a-z0-9/#_-]*$~D',$entry['url']));
            $targets["menus:$id"]="menus/$id.json";
        }
        foreach ($targets as $id=>$path) {
            if (isset($content[$path]) && $site_state!=='standard') $conflicts[]=$id;
            else $missing[]=$id;
        }
        $map=[];
        foreach ($starter['media'] as $media) {
            $file=basename($media['file']);
            $url="/assets/images/$slug/$file";
            $hash=hash('sha256',$package['files'][$media['file']]);
            $occupied=static fn(string $path): bool => isset($content[substr($path,1)]) && (!$installed || $content[substr($path,1)]!==$hash);
            if ($occupied($url)) $url="/assets/images/$slug/".substr($hash,0,12).'-'.$file;
            Package::check(!$occupied($url) && !isset($map[$media['url']]) && !in_array($url,$map,true),'conflict');
            $map[$media['url']]=$url;
            $mappings[]=$media['url'].' to '.$url;
        }
        $dependencies=$starter['dependencies'];
        $changes=['Stage '.$slug,'Keep existing integrations','Apply only the selected content and settings'];
        $changes[]='Set the theme favicon on activation unless the site already has a custom favicon';
        $report=compact('site_state','missing','conflicts','mappings','dependencies','changes')+['backup_available'=>is_writable($paths->dataPath()),'compatible'=>true];
        foreach ([$missing,$conflicts,$mappings,$dependencies] as $list) {
            Package::check(array_is_list($list) && count($list)<=200);
            foreach ($list as $value) Package::check(is_string($value) && strlen($value)<=240 && !preg_match('/[<>\x00-\x1f]/',$value));
        }
        return compact('map','report');
    }

    public function inspect(array $package): void
    {
        $tmp=$this->config->paths()->dataPath('integrations/theme-delivery/inspection-'.bin2hex(random_bytes(12)).'.zip');
        $zip=new ZipArchive();
        Package::check($zip->open($tmp,ZipArchive::CREATE|ZipArchive::EXCL)===true);
        try {
            foreach ($package['files'] as $name=>$bytes) {
                if (str_starts_with($name,'theme/')) Package::check($zip->addFromString(substr($name,6),$bytes));
            }
            Package::check($zip->close());
            $inspection=(new ThemeCompatibilityInspector())->inspect($tmp,$package['theme']['slug'].'.zip');
            Package::check($inspection['installable']);
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }

    /** Resolve only verified package media. Never fetch or copy an arbitrary branding URL. */
    private static function faviconMedia(array $package): ?string
    {
        $starter=$package['starter'];
        $icons=$logos=[];
        foreach ($starter['collections'] as $id=>$collection) {
            if (!in_array("collections:$id",Package::BRAND_COLLECTIONS,true)) continue;
            $brand=$collection['rows'][0]??[];
            $icons[]=$brand['favicon']??$brand['icon']??null;
            $logos[]=$brand['logo']??$brand['image']??null;
        }
        $candidates=[];
        foreach ($starter['media'] as $image) {
            $url=$image['url'];
            $name=pathinfo($image['file'],PATHINFO_FILENAME);
            $rank=match (true) {
                preg_match('/(?:^|[-_])(?:favicon|site[-_]icon)$/iD',$name)===1 => 0,
                in_array($url,$icons,true) => 1,
                in_array($url,$logos,true), $name==='logo' => 2,
                default => null,
            };
            if ($rank===null || isset($candidates[$rank])) continue;
            $bytes=$package['files'][$image['file']];
            $size=@getimagesizefromstring($bytes);
            if ($size && $size[0]===$size[1] && $size[0]<=4096 && strlen($bytes)<=1048576) {
                $candidates[$rank]=$url;
            }
        }
        return $candidates[0]??$candidates[1]??$candidates[2]??null;
    }

    /** A fixed, self-contained mark for themes with no usable square asset. */
    private function initialIcon(Paths $stage,array $theme): string
    {
        $initial=preg_match('/[A-Za-z0-9]/',$theme['name']??'',$match) ? strtoupper($match[0]) : '•';
        $svg='<svg xmlns="http://www.w3.org/2000/svg" width="192" height="192" viewBox="0 0 192 192">'
            .'<rect width="192" height="192" rx="32" fill="#0E68B0"/>'
            .'<text x="96" y="145" text-anchor="middle" font-family="sans-serif" font-weight="bold" font-size="138" fill="white">'.$initial.'</text></svg>';
        $relative='images/site/themes/'.hash('sha256',$svg).'.svg';
        $target=(new AssetManager($stage))->prepareTarget($relative);
        if (file_exists($target)) Package::check($this->files->read($target)===$svg,'conflict');
        else $this->files->write($target,$svg);
        return '/assets/'.$relative;
    }

    public function stage(string $root,array $package,array $review,array $before,array $choice,string $actor): array
    {
        $paths=$this->config->paths();
        $config=['config'=>'radpress/config','data'=>'radpress/data','content'=>'radpress/content','theme'=>'radpress/theme','public_root'=>$paths->publicPath()];
        $stage=new Paths($root,$config);
        $this->files->writeJson($stage->configPath('paths.json'),$config);
        foreach ($before as $key=>$hash) {
            $dest=self::path($stage,$key);
            $this->files->write($dest,$this->files->read(self::path($paths,$key)));
            Package::check(hash_file('sha256',$dest)===$hash,'revision_changed');
        }
        $theme=$package['theme'];
        $slug=$theme['slug'];
        $this->inspect($package);
        foreach ($package['files'] as $name=>$bytes) if (str_starts_with($name,'theme/')) {
            $this->files->write($stage->themePath($slug.'/'.substr($name,6)),$bytes);
        }
        Package::check((new ThemeManager($stage))->validate($slug)['ok']);
        $report=$review['report'];
        $all=$choice['mode']==='sample';
        Package::check(!$all || ($report['site_state']!=='populated' && !$choice['examples']),'conflict');
        Package::check(!array_diff($choice['examples'],$report['missing']),'conflict');
        $selected=$all?$report['missing']:$choice['examples'];
        $data=$package['starter'];
        $map=$review['map'];
        // A brand or menu selection alone must not silently import the example photography.
        $needed=[];
        foreach (['pages','posts'] as $type) foreach ($data[$type] as $item) {
            if (in_array($type.':'.$item['slug'],$selected,true)) $needed[]=$item;
        }
        foreach ($data['collections'] as $id=>$definition) {
            if (in_array("collections:$id",Package::BRAND_COLLECTIONS,true)?$choice['branding']:in_array("collections:$id",$selected,true)) $needed[]=$definition;
        }
        if ($choice['menus']) $needed[]=$data['menus'];
        $references=Package::json($needed);
        $favicon=self::faviconMedia($package);
        if ($favicon!==null || $selected || $choice['branding'] || $choice['menus']) {
            $assets=new AssetManager($stage);
            foreach ($data['media'] as $image) {
                if (!$all && $image['url']!==$favicon && !str_contains($references,$image['url'])) continue;
                $url=$map[$image['url']];
                $this->files->write($assets->prepareTarget(substr($url,8)),$package['files'][$image['file']]);
            }
            array_walk_recursive($data,static function(&$v) use ($map) { if (is_string($v)) $v=strtr($v,$map); });
        }
        $repo=new CollectionRepository($stage);
        foreach ($data['collections'] as $id=>$definition) {
            $brand=in_array("collections:$id",Package::BRAND_COLLECTIONS,true);
            if ($brand ? !$choice['branding'] : !in_array("collections:$id",$selected,true)) continue;
            Package::check(in_array("collections:$id",$report['missing'],true),'conflict');
            $draft=$repo->saveSchema($id,'',$definition['title'],$definition['fields'],true);
            $draft=$repo->applyBatch($id,$draft['revision'],array_map(static fn($row)=>['id'=>null,'values'=>$row],$definition['rows']));
            $repo->publish($id,$draft['revision']);
        }
        $site=$this->config->site();
        $site['theme_favicons'][$slug]=$favicon!==null ? $map[$favicon] : $this->initialIcon($stage,$theme);
        BrandAssetManager::selectTheme($site,$slug);
        $html=new HtmlContent($stage,$site);
        $pages=new PageRepository($stage,$this->files,$html);
        $posts=new PostRepository($stage,$this->files,$html);
        $routes=[];
        foreach (['pages','posts'] as $type) foreach ($data[$type] as $item) {
            $id=$item['slug'];
            if (!in_array("$type:$id",$selected,true)) continue;
            $input=array_intersect_key($item,array_flip(['title','slug','status','body','template']))
                +array_intersect_key($item['metadata'],array_flip(['seo_title','seo_description','author','category','published_at','featured_image','featured_image_alt']));
            if ($type==='pages') {
                $pages->save($input,$actor);
                $routes[]='/'.$id;
            } else {
                $posts->save($input+['post_type'=>$item['type']],$actor);
                $routes[]='/'.$item['type'];
                $routes[]=$posts->publicPath($id);
            }
        }
        if ($choice['menus']) foreach ($data['menus'] as $id=>$items) {
            Package::check(in_array("menus:$id",$report['missing'],true),'conflict');
            $menus=new MenuRepository($stage,$this->files);
            $menus->save(['name'=>$theme['menu_locations'][$id],'items'=>$items],$actor,$menus->load($id)['revision'],$id);
        }
        if ($choice['homepage']) {
            Package::check(in_array('pages:'.$data['homepage'],$selected,true),'conflict');
            $site['homepage']=$data['homepage'];
        }
        $this->files->writeJson($stage->configPath('site.json'),$site);
        $home=Router::homepageSlug($site);
        if ($pages->findBySlug($home)) $routes[]='/';
        // A theme-only installation on an empty site has no published homepage.
        // Exercise the native blog archive without manufacturing a public page.
        return $routes ? array_values(array_unique(array_diff($routes,['/'.$home]))) : ['/blog'];
    }

    public static function render(Config $config,string $path,array $query=[]): Response
    {
        $paths=$config->paths();
        $html=new HtmlContent($paths,$config->site());
        $files=new FileStore();
        $router=new Router(new Theme($paths,$config->site()),new PageRepository($paths,$files,$html),new PostRepository($paths,$files,$html),$config);
        $original=$_SERVER;
        $originalQuery=$_GET;
        $base=(string)parse_url($config->site()['base_url'],PHP_URL_PATH);
        $level=ob_get_level();
        try {
            // A theme can read GET directly. Isolate delivery checks from the caller and
            // suppress interactive features such as creating a visitor's demo session.
            $_GET=$query;
            $_SERVER=['BATOI_PRESS_DELIVERY'=>true,'SCRIPT_NAME'=>rtrim($base,'/').'/index.php','REQUEST_URI'=>rtrim($base,'/').$path,'REQUEST_METHOD'=>'GET','HTTPS'=>'on','HTTP_HOST'=>parse_url($config->site()['base_url'],PHP_URL_HOST)];
            return $router->dispatch(new Request('GET',$path,$query,[],$_SERVER));
        } finally {
            while (ob_get_level()>$level) ob_end_clean();
            $_GET=$originalQuery;
            $_SERVER=$original;
        }
    }

    public static function evidence(Config $config,array $routes,?Config $freshTarget=null): array
    {
        Package::check($routes!==[]);
        if ($freshTarget !== null) {
            Package::check(in_array('/',$routes,true) && str_starts_with($freshTarget->site()['base_url'] ?? '', 'https://'));
        }
        $proof=[];
        $assets=[];
        $mount=rtrim((string)parse_url($config->site()['base_url'],PHP_URL_PATH),'/');
        foreach ($routes as $path) {
            $response=self::render($config,$path);
            if ($path==='/' && $freshTarget !== null) {
                // Preview storage deliberately excludes the installation's security settings and keys.
                $request=new Request('GET','/',[],[],['HTTPS'=>'on']);
                $checks=HealthRules::homepageChecks(SecurityHeaders::apply($response,$request,$freshTarget));
                Package::check($checks && !in_array(false,$checks,true));
            }
            $body=$response->content();
            Package::check($response->status()===200 && str_contains($body,'data-uif=')
                && substr_count($body,'/assets/uif/uif.iife.js')===1 && substr_count($body,'/assets/uif/uif.js')===1
                && str_contains($body,'/theme-assets/'.$config->site()['theme'].'/'));
            preg_match_all('~\b(?:src|href)="'.preg_quote($mount,'~').'(/(?:theme-assets|assets/images|assets/uif)/[^"?#]+)~',$body,$matches);
            foreach ($matches[1] as $asset) {
                if (isset($assets[$asset])) continue;
                if (str_starts_with($asset,'/assets/uif/')) {
                    Package::check(!str_contains($asset,'..') && is_file($config->paths()->publicPath(ltrim($asset,'/'))));
                } else Package::check(self::render($config,$asset)->status()===200);
                $assets[$asset]=true;
            }
            $proof[$path]=hash('sha256',preg_replace('/(name="csrf_token" value=")[^"]+"/','$1"',$body));
        }
        return $proof;
    }
}
