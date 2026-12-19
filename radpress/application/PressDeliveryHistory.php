<?php
declare(strict_types=1);
namespace Batoi\Press\Application;

use Batoi\Press\Core\{Config,DeliveryPackage as Package,FileStore,Request,Response};
use Batoi\Press\Security\{RateLimiter,SecretStore,StudioPairing};

/** Private, read-only event receipts. There is no site management credential. */
final class PressDeliveryHistory
{
    public const PATH='/press-connect/history';

    public function __construct(private Config $config) {}

    private function secret(string $key): string
    {
        Package::check(PressConnect::validId($key));
        $path=$this->config->paths()->dataPath("security/press-connect/$key.key");
        Package::check(!is_link($path) && !is_link(dirname($path)));
        return $path;
    }

    public function prepare(array $pending,string $digest): string
    {
        $key=hash('sha256','press-connect-v1|'.$pending['state'].'|'.$digest);
        $seed=hash_hmac('sha256','press-events-v1|'.$key,$pending['verifier'],true);
        $path=$this->secret($key);
        if (!is_dir(dirname($path))) Package::check(@mkdir(dirname($path),0700,true) || is_dir(dirname($path)));
        (new FileStore())->write($path,(new SecretStore($this->config->paths()))->encrypt($seed));
        Package::check(chmod($path,0600));
        return $key;
    }

    private static function post(array $body): string
    {
        $curl=curl_init(PressConnect::ORIGIN.'/press-connect.php');
        $out='';
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>4,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>Package::json($body),
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk) use (&$out) {
                if (strlen($out)+strlen($chunk)>1024) return 0;
                $out.=$chunk;
                return strlen($chunk);
            }]);
        Package::check(curl_exec($curl) && curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200);
        return $out;
    }

    public function receipt(array $state): array
    {
        $key=PressConnect::binding($this->config,$state)['receipt'];
        $seed=(new SecretStore($this->config->paths()))->decrypt((new FileStore())->read($this->secret($key)));
        $secret=sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        $at=$state['events']['activation'];
        $back=$state['events']['rollback']??0;
        $signature=base64_encode(sodium_crypto_sign_detached("press-events-v1|$key|$at|$back",$secret));
        return compact('key','at','back','signature');
    }

    /** Called after the site lock has been released. The committed record also supports recovery. */
    public function notify(ThemeDelivery $delivery,string $id): void
    {
        try {
            $state=$delivery->record($id);
            if (isset($state['connect']['receipt'],$state['events']['activation'])) self::post(['event'=>$this->receipt($state)]);
        } catch (\Throwable) {
            // Studio retrieves missing receipts from this installation on the next history refresh.
        }
    }

    /** Earlier Press versions only recorded successful operations in the local audit log. */
    public function timeline(string $id,array $state): array
    {
        $events=$state['events']??[];
        if (isset($events['activation'])) return $events;
        $path=$this->config->paths()->dataPath('log/audit.jsonl');
        if (!is_file($path) || is_link($path) || !($file=fopen($path,'rb'))) return $events;
        try {
            while (($line=fgets($file,65536))!==false) {
                if (!str_contains($line,$id)) continue;
                $row=json_decode($line,true);
                if (($row['outcome']??'')!=='success' || ($row['target']??'')!==$id || ($row['user']??'')!==$state['actor']) continue;
                foreach (['activation','rollback'] as $stage) {
                    if ($stage==='rollback' && $state['stage']!=='rollback') continue;
                    if ($row['action']==='theme.package.'.$stage && ($at=strtotime($row['time']??''))) $events[$stage]??=$at;
                }
            }
        } finally { fclose($file); }
        return $events;
    }

    public function history(string $scope): array
    {
        if (!is_dir($this->config->paths()->dataPath('integrations/theme-delivery'))) return [];
        $delivery=new ThemeDelivery($this->config,[]);
        $events=[];
        foreach (glob($delivery->root.'/connect-*/record.json')?:[] as $path) {
            $id=basename(dirname($path));
            if (is_link($path) || is_link(dirname($path)) || !preg_match('/^connect-[a-f0-9]{32}$/D',$id)) continue;
            try {
                $s=$delivery->record($id);
                if (!isset($s['connect']) || !in_array($s['stage'],['activation','rollback'],true)) continue;
                $b=PressConnect::binding($this->config,$s);
                $prefix=implode('|',[$b['base_url'],$b['workspace_uid'],$b['application_uid'],$b['profile_uid'],$b['environment']]);
                if (!hash_equals(hash('sha256',$prefix),$scope)) continue;
                $times=$this->timeline($id,$s);
                if (!$times) continue;
                $events[]=['attempt'=>$id,'digest'=>$b['artifact_digest'],'source'=>$b['source'],'uid'=>$b['source_uid'],
                    'installation'=>$b['site_uid'],'at'=>$times['activation']??0,'back'=>$times['rollback']??0];
            } catch (\Throwable) { continue; }
        }
        return $events;
    }

    /** Resolve a one-use challenge with the fixed Studio origin before reading any delivery. */
    public function handle(Request $request): Response
    {
        $headers=['Cache-Control'=>'private, no-store'];
        try {
            StudioPairing::origin($this->config,$request);
            Package::check($request->method==='POST' && $request->header('Content-Type')==='application/json'
                && strlen($request->rawBody)<=256);
            $token=json_decode($request->rawBody,true,3,JSON_THROW_ON_ERROR)['history']??null;
            Package::check(PressConnect::validId($token) && (new RateLimiter($this->config->paths(),30,60))->consume('connect-history'));
            $scope=self::post(['history'=>$token]);
            Package::check(PressConnect::validId($scope));
            return Response::json(['challenge'=>hash('sha256',$token),'events'=>$this->history($scope)],200,$headers);
        } catch (\Throwable) { return Response::json([],403,$headers); }
    }
}
