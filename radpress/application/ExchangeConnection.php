<?php
declare(strict_types=1);
namespace Batoi\Press\Application;

use Batoi\Press\Core\{Config,DeliveryPackage as Package,FileStore};
use Batoi\Press\Security\SecretStore;

/** Bind an existing certified connector to its own Studio download issuer. */
final class ExchangeConnection
{
    public static function import(Config $config,string $raw): void
    {
        Package::check(strlen($raw)<=8192);
        $doc=json_decode($raw,true,4,JSON_THROW_ON_ERROR);
        Package::check(is_array($doc) && count($doc)===2 && is_string($doc['settings']??null) && is_string($doc['mac']??null));
        $body=base64_decode($doc['settings'],true);
        Package::check(is_string($body) && base64_encode($body)===$doc['settings']);
        $path=$config->paths()->dataPath('security/theme-connector.json');
        $files=new FileStore();
        $store=new SecretStore($config->paths());
        $delivery=new ThemeDelivery($config,[]);
        Package::check(!is_link($delivery->root.'/worker.lock') && !is_link($path.'.lock'));
        $worker=fopen($delivery->root.'/worker.lock','c+');
        Package::check($worker && flock($worker,LOCK_EX|LOCK_NB));
        try {
            $delivery->locked(static function() use ($files,$path,$body,$doc,$store,$config,$delivery) {
                new DeliveryConnector($config);
                $jobs=glob($delivery->root.'/jobs/*.json');
                Package::check(is_array($jobs));
                foreach ($jobs as $job) {
                    Package::check(isset($files->readJson($job)['sent']));
                }
                $files->mutateJson($path,static function(array $b) use ($store,$body,$doc) {
                    Package::check(($b['active']??false)===true && ($b['certified']??false)===true);
                    $callback=$store->decrypt($b['callback_secret']);
                    Package::check(strlen($callback)>=32 && hash_equals(hash_hmac('sha256',"press-exchange-setup-v1\n".$body,$callback),$doc['mac']));
                    $s=json_decode($body,true,6,JSON_THROW_ON_ERROR);
                    foreach (['workspace_uid','application_uid','profile_uid','site_uid','environment','base_url','origin','callback_url'] as $field) {
                        Package::check($b[$field]===($s[$field]??null));
                    }
                    $issuer=$b['origin'].'/platform-api/v1/workspaces/'.$b['workspace_uid'].'/apps/'.$b['application_uid'].'/press-theme-packages';
                    Package::check(($s['issuer']??null)===$issuer && ($s['token_url']??null)===$issuer.'/token' && ($s['client_uid']??null)===$b['profile_uid']
                        && is_int($s['expires']??null) && $s['expires']>time() && $s['expires']<=time()+1830
                        && is_array($s['issuer_keys']??null) && count($s['issuer_keys'])===1);
                    $kid=array_key_first($s['issuer_keys']);
                    $pem=$s['issuer_keys'][$kid];
                    Package::check(is_string($pem) && $kid==='press-'.hash('sha256',$pem) && str_starts_with($pem,'-----BEGIN PUBLIC KEY-----'));
                    $key=openssl_pkey_get_public($pem);
                    Package::check($key!==false);
                    $info=openssl_pkey_get_details($key);
                    Package::check($info['type']===OPENSSL_KEYTYPE_RSA && $info['bits']>=3072);
                    foreach (['issuer','issuer_keys','token_url','client_uid'] as $key) $b[$key]=$s[$key];
                    $b['client_secret']=$store->encrypt(bin2hex(hash_hkdf('sha256',$callback,32,'press-exchange-client-v1/'.$kid)));
                    return $b;
                });
            });
        } finally { fclose($worker); }
    }
}
