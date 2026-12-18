<?php
declare(strict_types=1);
namespace Batoi\Press\Application;

use Batoi\Press\Core\{DeliveryPackage as Package,Paths};
use Batoi\Press\Security\SecretStore;

/** Only a provisioned issuer may supply the short-lived download credential. */
class DeliveryTransport
{
    public function __construct(private Paths $paths,private array $binding) {}

    private function http(string $url,array $headers,?string $body,int $limit): string
    {
        $bytes='';
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>45,
            CURLOPT_HTTPHEADER=>$headers,CURLOPT_WRITEFUNCTION=>static function($ch,$part) use (&$bytes,$limit) {
                if (strlen($bytes)+strlen($part)>$limit) return 0;
                $bytes.=$part;
                return strlen($part);
            }]);
        if ($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
        $ok=curl_exec($ch);
        $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        Package::check($ok && $status>=200 && $status<300,'transport_failed');
        return $bytes;
    }

    public function download(array $r): string
    {
        $b=$this->binding;
        $claims=array_intersect_key($r,array_flip(['workspace_uid','delivery_uid','site_uid','profile_uid','environment','artifact_digest','request_digest']))
            +['app_uid'=>$r['application_uid'],'aud'=>'batoi-platform-api','client_uid'=>$b['client_uid'],'scope'=>'press-theme-packages:download'];
        $secret=(new SecretStore($this->paths))->decrypt($b['client_secret']);
        Package::check($secret!=='' && preg_match('~^https://[A-Za-z0-9.-]+(?::\d+)?/[A-Za-z0-9/_-]+$~D',$b['token_url'])===1);
        $response=$this->http($b['token_url'],['Content-Type: application/json','Authorization: Basic '.base64_encode($b['client_uid'].':'.$secret)],
            Package::json(['grant_type'=>'client_credentials']+$claims),20000);
        $token=json_decode($response,true,8,JSON_THROW_ON_ERROR)['access_token']??'';
        self::validateToken($token,$claims,$b);
        return $this->http($r['artifact_url'],['Authorization: Bearer '.$token],null,Package::MAX);
    }

    public static function validateToken(string $token,array $claims,array $binding): void
    {
        Package::check(strlen($token)<=16384 && (bool)preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/D',$token));
        [$h,$p,$s]=explode('.',$token);
        $decode=static fn($str)=>base64_decode(strtr($str,'-_','+/'),true);
        $header=json_decode($decode($h),true,8,JSON_THROW_ON_ERROR);
        $data=json_decode($decode($p),true,12,JSON_THROW_ON_ERROR);
        Package::check(is_array($header) && is_array($data) && is_string($header['kid']??null)
            && isset($binding['issuer_keys'][$header['kid']]) && ($header['alg']??null)==='RS256');
        $key=openssl_pkey_get_public($binding['issuer_keys'][$header['kid']]);
        Package::check($key && openssl_pkey_get_details($key)['type']===OPENSSL_KEYTYPE_RSA && openssl_pkey_get_details($key)['bits']>=2048
            && openssl_verify("$h.$p",$decode($s),$key,OPENSSL_ALGO_SHA256)===1);
        foreach ($claims+['iss'=>$binding['issuer']] as $field=>$value) Package::check(($data[$field]??null)===$value);
        foreach (['jti','sub'] as $field) Package::check((bool)preg_match('/^[a-zA-Z0-9._:-]{8,190}$/D',$data[$field]));
        Package::check(is_int($data['iat']) && is_int($data['exp']) && $data['exp']>time() && $data['iat']<=time()+30
            && ($data['nbf']??0)<=time()+30 && $data['exp']>$data['iat'] && $data['exp']-$data['iat']<=600);
    }

    public function send(string $body,array $headers): void
    {
        $this->http($this->binding['callback_url'],$headers,$body,1048576);
    }
}
