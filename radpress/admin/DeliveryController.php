<?php
declare(strict_types=1);
namespace Batoi\Press\Admin;

use Batoi\Press\Application\{DeliveryConnector,ThemeDelivery};
use Batoi\Press\Core\{Config,DeliveryPackage as Package,FileStore,Request,Response};
use Batoi\Press\Security\Csrf;

final class DeliveryController
{
    private array $binding=[];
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

    public function panel(): string
    {
        $setup='';
        try {
            $actor=$this->actor();
            new DeliveryConnector($this->config);
            $notice=$this->csrf->session()->pull('exchange_connected');
            if ($notice===true) $setup='<p class="bp-notice" role="status">Exchange settings saved. Verify Site Connection in Press Studio.</p>';
            $setup.='<details><summary>Connect Exchange downloads</summary><form method="post" action="/admin/themes/delivery" enctype="multipart/form-data" class="bp-form">'
                .'<p>In Press Studio, open Themes and choose Browse Exchange. Download the signed settings for this site and environment. Import the file within 30 minutes.</p>'
                .$this->csrf->field().'<input type="hidden" name="step" value="exchange_connection">'
                .'<label>Signed settings from Press Studio<input type="file" name="settings" accept=".json" required></label>'
                .'<label><input type="checkbox" name="confirm" value="yes" required> Replace the download settings for this site</label>'
                .AdminLayout::submitButton('Import settings','check').'</form></details>';
            $service=$this->service();
        } catch (\Throwable) {
            return AdminLayout::section('Theme delivery','<p>Connect and verify this site in Press Studio to receive signed themes.</p>'.$setup);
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
            if (!$this->belongs($s)) continue;
            $report=$s['review']['report'];
            $stage=$s['stage'];
            $owner=$s['actor']===$actor;
            $next=$owner?(self::NEXT[$stage]??null):($stage==='preflight' && str_starts_with($s['actor'],'studio:')?'preflight':null);
            $e=static fn($text)=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $status=['preflight'=>'Ready to review','install'=>'Installed inactive','preview'=>'Preview available','activation'=>'Activated','rollback'=>'Restored'];
            $revision=$s['revision'];
            if ($next==='rollback') $revision=$service->revision();
            $html.='<details><summary>'.$e($s['slug']).' · '.$status[$stage].' · '.($owner?'Admin':'Studio').' · '.$e(substr($id,0,12)).'</summary>';
            if ($revision!==$s['revision']) $html.='<p>Content changed since activation. Rollback keeps unrelated changes and stops if a file it would restore has been edited.</p>';
            if (isset($s['backup'])) $html.='<p>Backup of '.$e($s['previous']).' · '.$e(substr($s['backup'],0,12)).'</p>';
            foreach (['conflicts'=>'Keep existing','mappings'=>'Media destinations','dependencies'=>'Dependencies','changes'=>'Changes'] as $field=>$label) {
                if ($report[$field]) $html.='<p><strong>'.$label.'</strong> '.$e(implode(', ',$report[$field])).'</p>';
            }
            if ($stage==='preview') $html.=AdminLayout::buttonLink('Private preview','/theme-preview/'.$id.(in_array('/',$s['routes'],true)?'/':$s['routes'][0]),'site',true);
            if ($stage==='activation') $html.=AdminLayout::buttonLink('Manage content','/admin/collections','database',true);
            if ($next) {
                $html.='<form class="bp-form" method="post" action="/admin/themes/delivery">'.$this->csrf->field();
                foreach (['delivery'=>$id,'step'=>$next,'revision'=>$revision] as $name=>$value) $html.='<input type="hidden" name="'.$name.'" value="'.$e($value).'">';
                if ($next==='install') {
                    $html.='<label>Content<select name="mode"><option value="theme">Theme only or selected examples</option>';
                    if ($report['site_state']!=='populated') $html.='<option value="sample">All sample content</option>';
                    $html.='</select></label><details><summary>Choose missing examples</summary>';
                    foreach ($report['missing'] as $item) {
                        if (str_starts_with($item,'menus:') || in_array($item,['collections:estate-brand','collections:design-brand'],true)) continue;
                        $html.='<label><input type="checkbox" name="examples[]" value="'.$e($item).'"> '.$e($item).'</label>';
                    }
                    $html.='</details>';
                    foreach (['homepage'=>'Use the sample homepage','menus'=>'Use sample navigation','branding'=>'Apply branding'] as $flag=>$label) {
                        $html.='<label><input type="checkbox" name="'.$flag.'" value="yes"> '.$label.'</label>';
                    }
                }
                $html.='<label><input type="checkbox" name="confirm" value="yes" required> I confirm this step</label>'.AdminLayout::submitButton(self::LABEL[$next],'check').'</form>';
            }
            $html.='</details>';
        }
        return AdminLayout::section('Theme delivery and version history',$html);
    }

    public function submit(Request $request): Response
    {
        $post=$request->post;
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
            $service=$this->service();
            $id=ThemeDelivery::id($post['delivery']);
            $state=$service->record($id);
            $step=$post['step'];
            $review=$step==='preflight';
            Package::check($state && $this->belongs($state) && ($review?($state['stage']==='preflight' && str_starts_with($state['actor'],'studio:')):
                ($state['actor']===$actor && (self::NEXT[$state['stage']]??null)===$step)));
            $choice=$state['choice']??'{"mode":"inspect"}';
            if ($step==='install') {
                $options=['mode'=>$post['mode'],'examples'=>$post['mode']==='sample'?[]:($post['examples']??[])];
                foreach (['branding','menus','homepage'] as $flag) $options[$flag]=($post[$flag]??'')==='yes';
                $choice=Package::json($options);
            }
            $r=$state['scope']+['operation'=>'theme.package.'.$step,'delivery_uid'=>$review?'admin-'.bin2hex(random_bytes(12)):$id,
                'expected_revision'=>$post['revision'],'theme_revision'=>$state['installed']??'','restore_theme_revision'=>$state['previous']??'',
                'backup_digest'=>$state['backup']??'','content_choice'=>$choice];
            // Readers can hold a shared site lock while waiting for this owner's session.
            // Release the session before waiting for the exclusive delivery lock.
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $service->execute($r,$actor,$service->root.'/'.$id.'/package.zip');
            return Response::redirect('/admin/themes');
        } catch (\Throwable $e) {
            $message=($post['step']??'')==='exchange_connection'
                ? 'Check the site and finish any pending deliveries. Download fresh signed settings in Press Studio and try again.'
                : match($e->getMessage()) {
                'revision_changed'=>'Site content changed. Run a new review in Studio.',
                'backup_failed'=>'Check private backup storage and available disk space before retrying.',
                'conflict'=>'Keep conflicting content and check the selected homepage and navigation.',
                default=>'Check the connection, theme compatibility and content selection before retrying.',
            };
            return Response::html(AdminLayout::render('Theme delivery','<p>'.$message.'</p>'.AdminLayout::buttonLink('Back to themes','/admin/themes','back')),409);
        }
    }
}
