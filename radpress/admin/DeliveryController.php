<?php
declare(strict_types=1);
namespace Batoi\Press\Admin;

use Batoi\Press\Application\{DeliveryConnector,ThemeDelivery,PressConnect};
use Batoi\Press\Core\{Config,DeliveryPackage as Package,FileStore,Request,Response};
use Batoi\Press\Security\Csrf;

final class DeliveryController
{
    private array $binding=[];
    private const STATUS=['preflight'=>'Ready to review','install'=>'Installed inactive','preview'=>'Preview available','activation'=>'Activated','rollback'=>'Restored'];
    private const NEXT=['preflight'=>'install','install'=>'preview','preview'=>'activation','activation'=>'rollback'];
    private const LABEL=['preflight'=>'Review in Admin','install'=>'Back up and install inactive','preview'=>'Prepare private preview','activation'=>'Activate reviewed version','rollback'=>'Roll back to backup'];

    public function __construct(private Config $config,private Csrf $csrf,private array $user) {}

    private function actor(): string
    {
        Package::check(($this->user['role']??'')==='owner' && !empty($this->user['username']));
        return 'owner:'.$this->user['username'];
    }

    private function service(): ThemeDelivery
    {
        Package::check(isset((new DeliveryConnector($this->config))->capabilities()['theme.package']));
        $binding=$this->binding=(new FileStore())->readJson($this->config->paths()->dataPath('security/theme-connector.json'));
        return new ThemeDelivery($this->config,$binding['trust']);
    }

    private function belongs(array $state): bool
    {
        foreach (['workspace_uid','application_uid','profile_uid','site_uid','environment'] as $key) {
            if (($state['scope'][$key]??null)!==$this->binding[$key]) return false;
        }
        return true;
    }

    private function status(array $record): string
    {
        if ($record['stage']==='activation' && $record['slug']!==($this->config->site()['theme']??'default')) {
            return self::STATUS['install'];
        }
        return self::STATUS[$record['stage']];
    }

    public function panel(): string
    {
        $setup=AdminLayout::buttonLink('Browse Batoi Exchange',PressConnect::ORIGIN.'/exchange/','site',true,true);
        $records=glob($this->config->paths()->dataPath('integrations/theme-delivery/connect-*/record.json'))?:[];
        usort($records,static fn($a,$b)=>filemtime($b)<=>filemtime($a));
        foreach ($records as $file) {
            $record=(new FileStore())->readJson($file);
            if (isset($record['connect']) && $record['actor']===$this->actor()) {
                $setup.='<p>'.AdminLayout::buttonLink($record['slug'].' · '.$this->status($record),PressConnect::PATH.'?delivery='.basename(dirname($file)),'site',true).'</p>';
            }
        }
        try {
            $actor=$this->actor();
            new DeliveryConnector($this->config);
            $notice=$this->csrf->session()->pull('exchange_connected');
            if ($notice===true) $setup.='<p class="bp-notice" role="status">Exchange settings saved. Verify Site Connection in Press Studio.</p>';
            $setup.='<details><summary>Connect Exchange downloads</summary><form method="post" action="/admin/themes/delivery" enctype="multipart/form-data" class="bp-form">'
                .'<p>In Press Studio, open Themes and choose Browse Exchange. Download the signed settings for this site and environment. Import the file within 30 minutes.</p>'
                .$this->csrf->field().'<input type="hidden" name="step" value="exchange_connection">'
                .'<label>Signed settings from Press Studio<input type="file" name="settings" accept=".json" required></label>'
                .'<label><input type="checkbox" name="confirm" value="yes" required> Replace the download settings for this site</label>'
                .AdminLayout::submitButton('Import settings','check').'</form></details>';
            $service=$this->service();
        } catch (\Throwable) {
            return AdminLayout::section('Theme delivery','<p>Choose a theme in Press Studio. Review and activate it here.</p>'.$setup);
        }
        $html='<p>Connection configured. Choose a checked package below or continue in Studio.</p>'.$setup;
        foreach (glob($service->root.'/jobs/*.json') as $job) {
            $j=(new FileStore())->readJson($job);
            if (!isset($j['sent'])) $html.='<p>Waiting for processing or delivery confirmation. Check the scheduled worker if this persists.</p>';
            elseif (($j['event']['data']['status']??'')==='failed') $html.='<p>Delivery failed. Review conflicts and backup space, then verify again in Studio.</p>';
        }
        foreach (glob($service->root.'/*/record.json') as $file) {
            $id=basename(dirname($file));
            $s=$service->record($id);
            if (isset($s['connect']) || !$this->belongs($s)) continue;
            $html.=$this->review($s,$id,$service,$actor);
        }
        return AdminLayout::section('Theme delivery and version history',$html);
    }

    private function review(array $s,string $id,ThemeDelivery $service,string $actor): string
    {
        $report=$s['review']['report'];
        $stage=$s['stage'];
        $owner=$s['actor']===$actor;
        $next=$owner?(self::NEXT[$stage]??null):($stage==='preflight' && str_starts_with($s['actor'],'studio:')?'preflight':null);
        $e=static fn($text)=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $revision=$s['revision'];
        if ($next==='rollback') $revision=$service->revision($s);
        $local=isset($s['connect']);
        $title=$s['manifest']['meta']['slug'].' '.$s['manifest']['meta']['version'];
        $html=$local ? AdminLayout::pageHeader(ucwords(str_replace('-',' ',$title)),$this->status($s),
            AdminLayout::buttonLink('All themes','/admin/themes','back',true))
            : '<details id="'.$e($id).'"'.(isset($s['demo_parent']) && $next==='install'?' open':'').'><summary>'.$e($s['slug']).' · '.$this->status($s).' · '.($owner?'Admin':'Studio').' · '.$e(substr($id,0,12)).'</summary>';
        if ($revision!==$s['revision']) $html.='<p>Content changed since activation. Rollback keeps unrelated changes and stops if a file it would restore has been edited.</p>';
        if (isset($s['backup'])) $html.='<p>Backup of '.$e($s['previous']).' · '.$e(substr($s['backup'],0,12)).'</p>';
        if (isset($s['demo_parent'])) $html.='<p>Demo import for the installed theme. Rolling back this import keeps the theme installed.</p>';
        if ($local) $html.='<details><summary>Content, media and compatibility</summary>';
        foreach (['pages'=>'Pages','posts'=>'Posts','collections'=>'Section collections','menus'=>'Menus'] as $type=>$label) {
            $items=[];
            foreach ($report['missing'] as $item) {
                if (str_starts_with($item,$type.':')) $items[]=substr($item,strlen($type)+1);
            }
            if ($items) $html.='<p><strong>'.$label.' available ('.count($items).')</strong> '.$e(implode(', ',$items)).'</p>';
        }
        foreach (['conflicts'=>'Keep existing','mappings'=>'Media destinations','dependencies'=>'Dependencies','changes'=>'Changes'] as $field=>$label) {
            if ($report[$field]) $html.='<p><strong>'.$label.'</strong> '.$e(implode(', ',$report[$field])).'</p>';
        }
        if ($local) $html.='</details>';
        if (isset($s['choice'])) {
            $choice=ThemeDelivery::choice($s['choice']);
            $selection=$choice['mode']==='sample' ? ['Complete demo'] : $choice['examples'];
            foreach (['homepage','branding','menus'] as $flag) if ($choice[$flag]) $selection[]=$flag;
            $html.='<p><strong>Reviewed content</strong> '.$e(implode(', ',$selection) ?: 'Theme only').'</p>';
        }
        if ($stage==='preview') $html.=AdminLayout::buttonLink('Private preview','/theme-preview/'.$id.(in_array('/',$s['routes'],true)?'/':$s['routes'][0]),'site',true,true);
        if (in_array($stage,['install','preview'],true)) $html.=AdminLayout::buttonLink('Review permissions','/admin/security?theme='.rawurlencode($s['slug']).'#csp','shield',true);
        if ($stage==='activation' && is_dir($this->config->paths()->themePath($s['slug']))) {
            $html.=AdminLayout::buttonLink('Customize','/admin/themes/customize?theme='.rawurlencode($s['slug']),'edit',true)
                .AdminLayout::buttonLink('Manage content','/admin/collections','database',true);
        }
        if ($local) {
            $html.='<p>Site <strong>'.$e($s['connect']['base_url']).'</strong> · '.$e($s['scope']['environment']).'</p>';
            foreach (['activation'=>'Activated','rollback'=>'Rolled back'] as $event=>$label) {
                if (isset($s['events'][$event])) $html.='<p>'.$label.' '.gmdate('Y-m-d H:i:s',$s['events'][$event]).' UTC</p>';
            }
            if ($stage==='preflight') $html.='<p>Choose what to include. Press will create a backup and a private preview before you publish.</p>';
            if ($stage==='preview') $html.='<p>Only you can see this preview. Activation changes the public site.</p>';
            $html.=AdminLayout::buttonLink('Return to Press Studio',$s['connect']['studio'].'?publishing_view=themes&environment='.$s['scope']['environment'],'back',true);
        }
        if ($next) {
            $html.='<form class="bp-form" method="post" action="/admin/themes/delivery">'.$this->csrf->field();
            foreach (['delivery'=>$id,'step'=>$next,'revision'=>$revision] as $name=>$value) $html.='<input type="hidden" name="'.$name.'" value="'.$e($value).'">';
            if ($next==='install') {
                $html.='<input type="hidden" name="mode" value="theme">';
                if ($report['missing']) {
                    $checked=$this->csrf->session()->get('demo_selection')===$id ? ' checked' : '';
                    $html.='<label class="bp-check-option"><input type="checkbox" name="import_demo" value="yes"'.$checked.'><span>Import demo content and complete design</span></label>'
                        .'<p>Include pages, section collections, posts, media, branding and navigation. The new demo homepage becomes the site homepage if available. Existing conflicts listed above are kept.</p>';
                    $html.='<details><summary>Choose individual examples instead, or leave everything unchecked for the theme only</summary>';
                    foreach ($report['missing'] as $item) {
                        if (str_starts_with($item,'menus:') || in_array($item,Package::BRAND_COLLECTIONS,true)) continue;
                        $html.='<label><input type="checkbox" name="examples[]" value="'.$e($item).'"> '.$e($item).'</label>';
                    }
                    foreach (['homepage'=>'Use the sample homepage','menus'=>'Use sample navigation','branding'=>'Apply branding'] as $flag=>$label) {
                        if ($flag==='homepage' && isset($s['demo_homepage']) && !in_array('pages:'.$s['demo_homepage'],$report['missing'],true)) continue;
                        if ($flag==='branding' && array_intersect(Package::BRAND_COLLECTIONS,$report['conflicts'])) continue;
                        if ($flag==='menus' && array_filter($report['conflicts'],static fn($id)=>str_starts_with($id,'menus:'))) continue;
                        $html.='<label><input type="checkbox" name="'.$flag.'" value="yes"> '.$label.'</label>';
                    }
                    $html.='</details>';
                } else {
                    $html.='<p>All demo records already exist. Press will keep them and activate only the theme.</p>';
                }
            }
            $html.='<label><input type="checkbox" name="confirm" value="yes" required> I confirm this step</label>'.AdminLayout::submitButton(($local && $next==='install'?'Back up and preview':self::LABEL[$next]),'check').'</form>';
        }
        if (!$local) $html.='</details>';
        return $html;
    }

    private function connect(Request $request): Response
    {
        $actor=$this->actor();
        \Batoi\Press\Security\StudioPairing::origin($this->config,$request);
        $session=$this->csrf->session();
        $query=$request->query;
        $owner=$this->user['username'];
        $connect=new PressConnect($this->config);
        $path=PressConnect::PATH;
        if ($request->method==='GET' && isset($query['start'])) {
            $pending=$connect->begin($query['start'],$owner);
            $session->set('press_connect',$pending);
            // End the login form's redirect chain on this origin. The browser then
            // navigates separately to the Studio URL built from the validated selection.
            if (($query['resume']??'')==='1') {
                $title='Returning to Press Studio';
                $body=AdminLayout::pageHeader($title,'Review the selected theme and approve one download.')
                    .AdminLayout::buttonLink('Continue to Press Studio',$pending['authorize'],'site');
                return Response::html(AdminLayout::render($title,$body))
                    ->withHeader('Refresh','0; url='.$pending['authorize']);
            }
            return Response::redirect($pending['authorize'],303);
        }
        if ($request->method==='GET' && isset($query['delivery'])) {
            $id=ThemeDelivery::id($query['delivery']);
            $service=new ThemeDelivery($this->config,[]);
            $record=$service->record($id);
            PressConnect::binding($this->config,$record);
            Package::check($record['actor']===$actor);
            return Response::html(AdminLayout::render('Review theme',$this->review($record,$id,$service,$actor)));
        }
        $pending=$session->get('press_connect',[]);
        if ($request->method==='GET' && isset($query['code'])) {
            $connect->validate($pending,$owner,$query['state']??null);
            Package::check(PressConnect::validId($query['code']) && !isset($pending['code']));
            $session->set('press_connect',$pending+['code'=>$query['code']]);
            return Response::redirect($path.'?review='.$pending['state'],303);
        }
        $connect->validate($pending,$owner,$query['review']??$request->post['state']??null);
        Package::check(isset($pending['code']));
        if ($request->method==='GET') {
            $html=AdminLayout::pageHeader('Confirm theme download').'<form class="bp-form" method="post" action="'.$path.'">'.$this->csrf->field()
                .'<p>Download and check the signed theme from '.htmlspecialchars($pending['scope']['space']).' for '
                .htmlspecialchars($pending['base']).'. The public site will stay unchanged.</p>'
                .'<input type="hidden" name="state" value="'.$pending['state'].'"><input type="hidden" name="step" value="connect_receive">'
                .AdminLayout::submitButton('Check theme','check').AdminLayout::buttonLink('Cancel','/admin/themes','back',true).'</form>';
            return Response::html(AdminLayout::render('Confirm theme download',$html));
        }
        Package::check($request->method==='POST' && is_string($request->post['csrf_token']??null)
            && $this->csrf->validate($request->post['csrf_token']));
        $session->pull('press_connect');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        $id=$connect->receive($pending,$pending['code']);
        return Response::redirect($path.'?delivery='.$id,303);
    }

    public function submit(Request $request): Response
    {
        $post=$request->post;
        if ($request->method==='GET' || ($post['step']??'')==='connect_receive') {
            try {
                $response=$this->connect($request);
            } catch (\Throwable $e) {
                $reason=match ($e->getMessage()) {
                    'expired'=>'The approval expired or no longer matches this site. Start again in Press Studio.',
                    'download'=>'The download failed. Check HTTPS access to Batoi and request a new download in Studio.',
                    'backup_failed'=>'Check the available space and private backup storage on this site.',
                    'conflict'=>'This theme is already installed or conflicts with site content. Review it in Themes.',
                    default=>'Check the site address, theme signature and Press version before retrying in Studio.',
                };
                $response=Response::html(AdminLayout::render('Theme unavailable',
                    AdminLayout::pageHeader('Theme unavailable',$reason)
                    .AdminLayout::buttonLink('Back to themes','/admin/themes','back')),409);
            }
            return $response->withHeader('Cache-Control','private, no-store')->withHeader('Referrer-Policy','no-referrer');
        }
        if ($request->method!=='POST' || ($this->user['role']??'')!=='owner' || ($post['confirm']??'')!=='yes'
            || !is_string($post['csrf_token']??null) || !$this->csrf->validate($post['csrf_token'])) return Response::html('Access denied.',403);
        try {
            $actor=$this->actor();
            if (($post['step']??'')==='exchange_connection') {
                $file=$_FILES['settings']??[];
                Package::check(($file['error']??null)===UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']));
                $raw=file_get_contents($file['tmp_name'],false,null,0,8193);
                if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
                \Batoi\Press\Application\ExchangeConnection::import($this->config,$raw);
                $this->csrf->session()->set('exchange_connected',true);
                return Response::redirect('/admin/themes');
            }
            $id=ThemeDelivery::id($post['delivery']);
            $state=(new ThemeDelivery($this->config,[]))->record($id);
            $local=isset($state['connect']);
            if ($local) {
                \Batoi\Press\Security\StudioPairing::origin($this->config,$request);
                $this->binding=PressConnect::binding($this->config,$state);
                $service=new ThemeDelivery($this->config,$this->binding['trust']);
            } else $service=$this->service();
            $step=$post['step'];
            if ($step==='demo') {
                Package::check($state && $this->belongs($state));
                if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
                $newId=$service->startDemo($id,$actor,$post['revision']);
                if (($post['import_demo']??'')==='yes') $this->csrf->session()->set('demo_selection',$newId);
                return Response::redirect($local ? PressConnect::PATH.'?delivery='.$newId : '/admin/themes#'.$newId,303);
            }
            $review=$step==='preflight';
            Package::check($state && $this->belongs($state) && ($review?($state['stage']==='preflight' && str_starts_with($state['actor'],'studio:')):
                ($state['actor']===$actor && (self::NEXT[$state['stage']]??null)===$step)));
            $choice=$state['choice']??'{"mode":"inspect"}';
            if ($step==='install') {
                $demo=($post['import_demo']??'')==='yes';
                $mode=$demo?'sample':($post['mode']??'theme');
                $options=['mode'=>$mode,'examples'=>$mode==='sample'?[]:($post['examples']??[])];
                foreach (['branding','menus','homepage'] as $flag) $options[$flag]=$mode==='sample' || ($post[$flag]??'')==='yes';
                $report=$state['review']['report'];
                if ($demo && $report['site_state']==='populated') {
                    // Use the existing selective protocol. Never replace an existing record.
                    $menus=static fn($id)=>str_starts_with($id,'menus:');
                    $missing=$report['missing'];
                    $options=[
                        'mode'=>'theme',
                        'examples'=>array_values(array_diff($missing,Package::BRAND_COLLECTIONS,array_filter($missing,$menus))),
                        'branding'=>!array_intersect(Package::BRAND_COLLECTIONS,$report['conflicts']),
                        'menus'=>!array_filter($report['conflicts'],$menus),
                        'homepage'=>in_array('pages:'.($state['demo_homepage']??''),$missing,true),
                    ];
                }
                $choice=Package::json($options);
            }
            $r=$state['scope']+['operation'=>'theme.package.'.$step,'delivery_uid'=>$review?'admin-'.bin2hex(random_bytes(12)):$id,
                'expected_revision'=>$post['revision'],'theme_revision'=>$state['installed']??'','restore_theme_revision'=>$state['previous']??'',
                'backup_digest'=>$state['backup']??'','content_choice'=>$choice];
            // Readers can hold a shared site lock while waiting for this owner's session.
            // Release the session before waiting for the exclusive delivery lock.
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $service->execute($r,$actor,$service->root.'/'.$id.'/package.zip');
            if ($local) {
                if (!isset($state['demo_parent']) && in_array($step,['activation','rollback'],true)) {
                    (new \Batoi\Press\Application\PressDeliveryHistory($this->config))->notify($service,$id);
                }
                if ($step==='install') {
                    $installed=$service->record($id);
                    $service->execute($state['scope']+['operation'=>'theme.package.preview','delivery_uid'=>$id,
                        'expected_revision'=>$installed['revision'],'theme_revision'=>$installed['installed'],
                        'restore_theme_revision'=>$installed['previous'],'backup_digest'=>$installed['backup'],'content_choice'=>$choice],$actor);
                }
                return Response::redirect(PressConnect::PATH.'?delivery='.$id,303);
            }
            return Response::redirect('/admin/themes');
        } catch (\Throwable $e) {
            if ($e->getCode()===409 && isset($state['slug'])) {
                $slug=($post['step']??'')==='rollback'?($state['previous']??'default'):$state['slug'];
                return Response::html(AdminLayout::render('Theme delivery','<p class="bp-error">Review the theme permissions in Security before trying again.</p>'
                    .AdminLayout::buttonLink('Review permissions','/admin/security?theme='.rawurlencode($slug).'#csp','shield',true)),409);
            }
            $message=($post['step']??'')==='exchange_connection'
                ? 'Check the site and finish any pending deliveries. Download fresh signed settings in Press Studio and try again.'
                : match($e->getMessage()) {
                'revision_changed'=>'Site content changed. Reopen the theme in Admin to review the latest version before continuing.',
                'backup_failed'=>'Check private backup storage and available disk space before retrying.',
                'conflict'=>'Keep conflicting content and check the selected homepage and navigation.',
                default=>'Check the connection, theme compatibility and content selection before retrying.',
            };
            return Response::html(AdminLayout::render('Theme delivery','<p>'.$message.'</p>'.AdminLayout::buttonLink('Back to themes','/admin/themes','back')),409);
        }
    }
}
