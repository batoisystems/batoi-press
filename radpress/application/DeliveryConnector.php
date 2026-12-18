<?php
declare(strict_types=1);
namespace Batoi\Press\Application;

use Batoi\Press\Core\{Config,DeliveryPackage as Package,FileStore,Request,Response};
use Batoi\Press\Security\SecretStore;
use Throwable;

final class DeliveryConnector
{
    public const VERIFY='/api/platform/v1/site/verify';
    public const PREFIX='/api/platform/v2/themes/';
    private const COMMON='contract operation workspace_uid application_uid profile_uid site_uid environment expected_revision callback';
    private const PACKAGE='delivery_uid source source_uid artifact_digest artifact_url theme_revision restore_theme_revision backup_digest content_choice request_digest installation_mode';
    private FileStore $files;
    private ThemeDelivery $service;
    private array $binding;
    private DeliveryTransport $transport;

    public function __construct(private Config $config,?DeliveryTransport $transport=null)
    {
        $this->files=new FileStore();
        $path=$config->paths()->dataPath('security/theme-connector.json');
        Package::check(is_file($path) && !is_link($path),'unconfigured');
        $b=$this->binding=$this->files->readJson($path);
        Package::check(($b['active']??false)===true && !empty($b['installation_id']) && ($b['installation_id']??'')===(new HealthIdentity($config->paths()))->current()
            && $b['base_url']===HealthIdentity::base($config->site()) && str_starts_with($b['base_url'],'https://')
            && preg_match('~^https://[a-zA-Z0-9.-]+(?::\d+)?$~D',$b['origin'])
            && preg_match('~^'.preg_quote($b['origin'],'~').'/go/ingress/interface/[a-z_-]+/endpoint/[a-zA-Z0-9_-]+/provider/batoi_press/$~D',$b['callback_url']));
        foreach (['site_uid','application_uid','profile_uid','workspace_uid','environment','client_uid'] as $key) ThemeDelivery::id($b[$key]);
        $this->service=new ThemeDelivery($config,$b['trust']);
        $this->transport=$transport??new DeliveryTransport($config->paths(),$b);
    }

    private static function uuid(): string
    {
        $v=random_bytes(16);
        $v[6]=chr((ord($v[6])&15)|64);
        $v[8]=chr((ord($v[8])&63)|128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($v),4));
    }

    private function validate(string $path,array $r,string $key,string $trace): void
    {
        $b=$this->binding;
        $verify=$path===self::VERIFY;
        $stage=substr($path,strlen(self::PREFIX));
        $operation=$verify?'site.verify':'theme.package.'.$stage;
        $event=$verify?'press.site.verification.completed':'press.'.$operation.'.completed';
        $fields=explode(' ',self::COMMON.($verify?'':' '.self::PACKAGE));
        Package::check(($verify || (isset(ThemeDelivery::STAGES[$stage]) && $path===self::PREFIX.$stage))
            && count($r)===count($fields) && !array_diff($fields,array_keys($r)) && $r['operation']===$operation
            && ($b['operations'][$operation]??'')===($verify?'read':ThemeDelivery::STAGES[$stage])
            && $r['contract']==='batoi.press.control/'.($verify?'1':'2').'.0.0'
            && preg_match('/^[a-zA-Z0-9._:-]{1,160}$/D',$key) && preg_match('/^[a-zA-Z0-9_-]{1,36}$/D',$trace));
        foreach ($r as $field=>$value) if ($field!=='callback') Package::check(is_string($value));
        foreach (['workspace_uid','application_uid','profile_uid','site_uid','environment'] as $field) {
            if ($verify && $field==='site_uid' && $r[$field]==='') continue;
            Package::check($b[$field]===$r[$field]);
        }
        $callback=['url'=>$b['callback_url'],'contract_key'=>'batoi.press.event','contract_version'=>'1.0.0','event_type'=>$event];
        Package::check(is_array($r['callback']) && count($r['callback'])===4);
        foreach ($callback as $field=>$value) Package::check(($r['callback'][$field]??null)===$value);
        if ($verify) return;
        Package::check(isset($this->capabilities()['theme.package']));
        ThemeDelivery::id($r['delivery_uid']);
        ThemeDelivery::id($r['source_uid']);
        $url=$b['origin'].'/platform-api/v1/workspaces/'.$b['workspace_uid'].'/apps/'.$b['application_uid'].'/press-theme-packages/'.$r['delivery_uid'].'/result';
        Package::check($key==='press-package-'.$r['request_digest'] && $r['artifact_url']===$url
            && in_array($r['source'],['exchange','generated'],true) && $r['installation_mode']==='inactive');
        foreach (['artifact_digest','request_digest','expected_revision'] as $field) Package::check((bool)preg_match('/^[0-9a-f]{64}$/D',$r[$field]));
        $early=in_array($stage,['preflight','install'],true);
        foreach (['theme_revision','restore_theme_revision','backup_digest'] as $field) {
            $pattern=$field==='backup_digest'?'~^[a-f0-9]{64}$~D':'~^[a-zA-Z0-9_.:@/-]{1,190}$~D';
            Package::check($early?$r[$field]==='':preg_match($pattern,$r[$field])===1);
        }
        if ($stage==='preflight') Package::check(json_decode($r['content_choice'],true)===['mode'=>'inspect']);
        else ThemeDelivery::choice($r['content_choice']);
    }

    public function accept(Request $request): Response
    {
        $b=$this->binding;
        Package::check($request->method==='POST' && !$request->query && !$request->post && strlen($request->rawBody)<=32768
            && strtolower(trim(explode(';',$request->header('Content-Type'))[0]))==='application/json'
            && in_array($request->server['HTTPS']??'',['on','1'],true)
            && 'https://'.$request->header('Host').($request->server['REQUEST_URI']??'')===$b['base_url'].$request->path
            && !$request->header('Origin') && !$request->header('Cookie')
            && preg_match('/^Bearer ([a-zA-Z0-9._~-]{32,2048})$/D',$request->header('Authorization'),$matches)
            && hash_equals($b['credential_sha256'],hash('sha256',$matches[1])));
        $r=json_decode($request->rawBody,true,12,JSON_THROW_ON_ERROR);
        $key=$request->header('Idempotency-Key');
        $trace=$request->header('X-Batoi-Trace-Id');
        $this->validate($request->path,$r,$key,$trace);
        $file=$this->service->root.'/jobs/'.hash('sha256',$key).'.json';
        $payload=hash('sha256',$request->rawBody);
        $caller=$b['client_uid'];
        $binding=$this->identity();
        $path=$request->path;
        // mutateJson serializes first acceptance. A replay must never overwrite an advancing job.
        if (is_file($file)) {
            $job=$this->files->readJson($file);
            Package::check($job['payload']===$payload && $job['binding']===$binding,'conflict');
            return Response::json($job['receipt'],202);
        }
        $prior=null;
        try {
            $job=$this->files->mutateJson($file,static function($old) use (&$prior,$payload,$r,$key,$trace,$caller,$binding,$path) {
                if ($old) {
                    Package::check($old['payload']===$payload && $old['binding']===$binding,'conflict');
                    $prior=$old;
                    throw new \LogicException('replay');
                }
                $receipt=['accepted'=>true,'operation_uid'=>self::uuid(),'request_trace_uid'=>$trace];
                return compact('receipt','payload','r','key','trace','caller','binding','path')+['attempts'=>0,'due'=>0];
            });
        } catch (\LogicException $e) {
            if (!$prior) throw $e;
            $job=$prior;
        }
        return Response::json($job['receipt'],202);
    }

    private function identity(): string
    {
        $b=$this->binding;
        unset($b['trust'],$b['callback_secret'],$b['client_secret'],$b['credential_sha256'],$b['issuer_keys']);
        return hash('sha256',Package::json($b));
    }

    public function capabilities(): array
    {
        $b=$this->binding;
        $caps=$this->service->capabilities();
        $ready=isset($caps['theme.package']) && ($b['operations']['site.verify']??'')==='read'
            && ($b['certified']??false)===true && !empty($b['issuer_keys']) && !empty($b['issuer']) && !empty($b['token_url'])
            && !empty($b['client_secret']) && !empty($b['callback_secret']);
        foreach (ThemeDelivery::STAGES as $stage=>$authority) $ready=$ready && ($b['operations']['theme.package.'.$stage]??'')===$authority;
        if ($ready) {
            try {
                $store=new SecretStore($this->config->paths());
                $ready=strlen($store->decrypt($b['callback_secret']))>=32 && $store->decrypt($b['client_secret'])!==''
                    && preg_match('~^https://[A-Za-z0-9.-]+(?::\d+)?/[A-Za-z0-9/_-]+$~D',$b['token_url'])
                    && array_filter($b['issuer_keys'],static function($pem) {
                        $key=openssl_pkey_get_public($pem);
                        return $key && openssl_pkey_get_details($key)['type']===OPENSSL_KEYTYPE_RSA && openssl_pkey_get_details($key)['bits']>=2048;
                    });
            } catch (Throwable) { $ready=false; }
        }
        if (!$ready) unset($caps['theme.package']);
        return $caps;
    }

    public function work(): int
    {
        $lock=fopen($this->service->root.'/worker.lock','c+');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return 0;
        $this->service->locked(static fn()=>null);
        $count=0;
        try {
            foreach (glob($this->service->root.'/jobs/*.json') as $path) {
                $job=$this->files->readJson($path);
                if (!empty($job['sent']) || $job['due']>time() || $job['binding']!==$this->identity()) continue;
                $r=$job['r'];
                if (!isset($job['event'])) {
                    $data=array_intersect_key($r,array_flip(explode(' ',self::COMMON.' delivery_uid source source_uid artifact_digest request_digest')));
                    unset($data['callback']);
                    $data['site_uid']=$this->binding['site_uid'];
                    $data+=['request_trace_uid'=>$job['trace'],'operation_idempotency_key'=>$job['key']];
                    try {
                        $this->validate($job['path'],$r,$job['key'],$job['trace']);
                        if ($r['operation']==='site.verify') {
                            $result=$this->service->locked(fn()=>['remote_revision'=>$this->service->revision(),'capabilities'=>$this->capabilities()]);
                            $result['evidence_digest']=hash('sha256',Package::json($result));
                        } else {
                            $archive=null;
                            if (in_array($r['operation'],['theme.package.preflight','theme.package.install'],true)) {
                                $archive=$path.'.zip';
                                if (!is_file($archive)) {
                                    try { $bytes=$this->transport->download($r); }
                                    catch (Throwable $e) {
                                        if (++$job['attempts']<=4) {
                                            $job['due']=time()+(1<<$job['attempts']);
                                            $this->files->writeJson($path,$job);
                                            continue;
                                        }
                                        throw $e;
                                    }
                                    Package::check(hash('sha256',$bytes)===$r['artifact_digest']);
                                    $this->files->write($archive,$bytes);
                                }
                            }
                            $result=$this->service->execute($r,'studio:'.$job['caller'],$archive);
                            if ($archive && is_file($archive)) unlink($archive);
                        }
                        $data+=['status'=>'succeeded']+$result;
                    } catch (Throwable $e) {
                        $data+=['status'=>'failed','reason'=>in_array($e->getMessage(),['revision_changed','backup_failed','conflict','incompatible'],true)?$e->getMessage():'incompatible'];
                    }
                    $uid=$job['receipt']['operation_uid'];
                    $job['event']=['trace_id'=>$job['trace'],'idempotency_key'=>$uid,'event_type'=>$r['callback']['event_type'],'occurred_at'=>gmdate(DATE_ATOM),'data'=>$data];
                    $job['attempts']=0;
                    $this->files->writeJson($path,$job);
                }
                $body=Package::json($job['event']);
                $timestamp=time();
                $uid=$job['receipt']['operation_uid'];
                $secret=(new SecretStore($this->config->paths()))->decrypt($this->binding['callback_secret']);
                Package::check(strlen($secret)>=32);
                $sig=hash_hmac('sha256',$timestamp."\n".$uid."\n".$body,$secret);
                try {
                    $this->transport->send($body,['Content-Type: application/json',"X-Batoi-Timestamp: $timestamp","X-Batoi-Delivery: $uid",
                        "X-Batoi-Signature: sha256=$sig",'X-Batoi-Contract-Version: 1.0.0','X-Batoi-Event: '.$job['event']['event_type']]);
                    $job['sent']=time();
                    $count++;
                } catch (Throwable) {
                    $job['due']=time()+min(3600,1<<min(12,++$job['attempts']));
                }
                $this->files->writeJson($path,$job);
            }
        } finally { fclose($lock); }
        return $count;
    }
}
