<?php
declare(strict_types=1);
namespace Batoi\Press\Application;

use Batoi\Press\Core\{Config,DeliveryPackage as Package,FileStore};

/**
 * A browser authorizes one download. Studio never receives a Press password,
 * hosting access or a credential that can change the public site.
 */
final class PressConnect
{
    public const ORIGIN='https://www.batoi.com';
    public const PATH='/admin/themes/delivery';
    private const META_LIMIT=16384;
    public function __construct(private Config $config) {}

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-f0-9]{64}$/D',$id)===1;
    }

    public static function selection(mixed $value): array
    {
        Package::check(is_string($value) && strlen($value)<=600);
        $parts=explode('.', $value);
        Package::check(count($parts)===7);
        [$space,$workspace,$application,$profile,$environment,$source,$release]=$parts;
        Package::check(preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/D',$space)===1
            && in_array($environment,['live','sandbox','beta'],true)
            && in_array($source,['exchange','generated'],true));
        foreach ([$workspace,$application,$profile,$release] as $id) {
            Package::check(preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$id)===1);
        }
        return ['space'=>$space,'workspace_uid'=>$workspace,'application_uid'=>$application,
            'profile_uid'=>$profile,'environment'=>$environment,'source'=>$source,'source_uid'=>$release];
    }

    public function begin(string $selection,string $owner): array
    {
        $scope=self::selection($selection);
        $base=HealthIdentity::base($this->config->site());
        Package::check($base && str_starts_with($base,'https://') && $owner!=='');
        $verifier=bin2hex(random_bytes(32));
        $state=bin2hex(random_bytes(32));
        $site=(new HealthIdentity($this->config->paths()))->initialize();
        $studio=self::ORIGIN.'/ws/'.$scope['space'].'/bpstudio/press-sites/'.$scope['application_uid'].'/';
        $params=['publishing_view'=>'themes','theme_view'=>$scope['source']==='generated'?'create':'exchange',
            'environment'=>$scope['environment'],'connect'=>$selection,'state'=>$state,
            'challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),
            'installation'=>$site,'origin_hash'=>hash('sha256',$base)];
        $scope['site_uid']=$site;
        return compact('scope','state','verifier','base','owner','studio')+
            ['until'=>time()+600,'authorize'=>$studio.'?'.http_build_query($params)];
    }

    public function validate(array $pending,string $owner,mixed $state): void
    {
        Package::check(self::validId($state) && hash_equals($pending['state']??'',$state)
            && ($pending['until']??0)>time() && $pending['owner']===$owner
            && HealthIdentity::base($this->config->site())===$pending['base']
            && (new HealthIdentity($this->config->paths()))->current()===$pending['scope']['site_uid'],'expired');
    }

    /** Write the response to private temporary storage with a strict byte limit. */
    public function receive(array $pending,string $code): string
    {
        Package::check(self::validId($code),'expired');
        $file=tmpfile();
        Package::check($file!==false,'backup_failed');
        try {
            $curl=curl_init(self::ORIGIN.'/press-connect.php');
            $remaining=Package::MAX+self::META_LIMIT;
            curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>90,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/octet-stream'],
                CURLOPT_POSTFIELDS=>Package::json(['code'=>$code,'verifier'=>$pending['verifier'],'state'=>$pending['state']]),
                CURLOPT_WRITEFUNCTION=>static function($ch,$chunk) use ($file,&$remaining) {
                    $remaining-=strlen($chunk);
                    return $remaining<0?0:fwrite($file,$chunk);
                }]);
            Package::check(curl_exec($curl) && curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200,'download');
            rewind($file);
            return $this->inspect($pending,$file);
        } finally { fclose($file); }
    }

    public function inspect(array $pending,$stream): string
    {
        $line=fgets($stream,self::META_LIMIT);
        Package::check($line && str_ends_with($line,"\n"),'download');
        $doc=json_decode($line,true,12,JSON_THROW_ON_ERROR);
        $scope=$pending['scope'];
        Package::check($doc['base']===$pending['base'] && $doc['state']===$pending['state']
            && $doc['expires']>time() && $doc['expires']<=time()+330
            && self::validId($doc['digest']) && $doc['scope']===$scope,'expired');
        $archive=tmpfile();
        Package::check($archive!==false,'backup_failed');
        try {
            $count=stream_copy_to_stream($stream,$archive,Package::MAX+1);
            Package::check($count>0 && $count<=Package::MAX && fflush($archive),'download');
            $path=stream_get_meta_data($archive)['uri'];
            $scope['artifact_digest']=$doc['digest'];
            $id='connect-'.substr($pending['state'],0,32);
            $binding=$scope+['active'=>true,'installation_id'=>$scope['site_uid'],'base_url'=>$pending['base'],'trust'=>$doc['trust'],'studio'=>$pending['studio']];
            if (($doc['events']??0)===1) $binding['receipt']=(new PressDeliveryHistory($this->config))->prepare($pending,$doc['digest']);
            $service=new ThemeDelivery($this->config,$binding['trust']);
            $service->execute($scope+['delivery_uid'=>$id,'operation'=>'theme.package.preflight',
                'expected_revision'=>$service->revision(),'content_choice'=>'{"mode":"inspect"}',
                'theme_revision'=>'','restore_theme_revision'=>'','backup_digest'=>''],
                'owner:'.$pending['owner'],$path,$binding);
            return $id;
        } finally { fclose($archive); }
    }

    public static function binding(Config $config,array $record): array
    {
        $binding=$record['connect']??[];
        Package::check($binding && $binding['base_url']===HealthIdentity::base($config->site())
            && $binding['site_uid']===(new HealthIdentity($config->paths()))->current());
        foreach ($record['scope'] as $key=>$value) Package::check($binding[$key]===$value);
        return $binding;
    }
}
