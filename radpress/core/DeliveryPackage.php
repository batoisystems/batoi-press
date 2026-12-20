<?php
declare(strict_types=1);
namespace Batoi\Press\Core;

use RuntimeException;
use ZipArchive;

/** The package cannot select a trust store or introduce a new executable template. */
final class DeliveryPackage
{
    public const MAX = 78643200;
    public const PUBLISHER = 'f7c5159f-e766-4dd9-a795-72245bf21937';
    public const KID = 'batoi-systems-exchange-press-v1';
    public const PIN = 'e2507997d569f3c717f2f5bb8fa728c36923c49f24af90a2f0797b50cb0fde45';

    // Identity and byte inventory are pinned together, never selected by the package.
    public const EXCHANGE_THEMES = [
        'real-estate-1-2-0'=>['slug'=>'real-estate','version'=>'1.2.0','inventory'=>'exchange','archive'=>'journal'],
        'association-1-0-0'=>['slug'=>'association','version'=>'1.0.0','inventory'=>'association','archive'=>'insights'],
        'e-commerce-1-0-0'=>['slug'=>'e-commerce','version'=>'1.0.0','inventory'=>'e-commerce','archive'=>'fieldnotes'],
        'newspaper-1-0-0'=>['slug'=>'newspaper','version'=>'1.0.0','inventory'=>'newspaper','archive'=>'dispatch'],
    ];
    public const BRAND_COLLECTIONS = ['collections:estate-brand','collections:design-brand','collections:association-brand','collections:e-commerce-brand','collections:newspaper-brand'];

    public static function json(array $a): string
    {
        return json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function check(bool $ok, string $reason = 'incompatible'): void
    {
        if (!$ok) throw new RuntimeException($reason);
    }

    public static function pins(): array
    {
        return (new FileStore())->readJson(__DIR__.'/delivery-pins.json');
    }

    public static function key(array $trust, string $source, string $kid): string
    {
        self::check(in_array($source, ['exchange','generated'], true) && preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D',$kid) === 1);
        $record = $trust[$source][$kid] ?? [];
        $key = base64_decode($record['public_key'] ?? '', true);
        self::check($key !== false && strlen($key) === 32 && base64_encode($key) === $record['public_key']
            && ($record['alg'] ?? '') === 'Ed25519' && ($record['active'] ?? null) === true
            && hash('sha256',$key) === ($record['sha256'] ?? '')
            && ($record['not_before'] ?? 0) <= time() && ($record['expires'] ?? PHP_INT_MAX) > time());
        $other = $trust[$source === 'generated' ? 'exchange' : 'generated'] ?? [];
        self::check(!isset($other[$kid]) && !in_array($record['public_key'],array_column($other,'public_key'),true));
        if ($source === 'exchange') {
            self::check(($record['publisher_uid'] ?? '') === self::PUBLISHER);
            self::check(($kid === self::KID) === ($record['sha256'] === self::PIN));
        } else self::check($kid !== self::KID && $record['sha256'] !== self::PIN);
        return $key;
    }

    public static function verify(string $archive, array $request, array $trust, string $base, string $version): array
    {
        self::check(is_file($archive) && filesize($archive) <= self::MAX && hash_file('sha256',$archive) === $request['artifact_digest']);
        $zip = new ZipArchive();
        self::check($zip->open($archive,ZipArchive::RDONLY) === true);
        try {
            self::check($zip->numFiles <= 1001);
            $total = $overhead = 0;
            $seen = $files = [];
            for ($i=0; $i<$zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                self::check(strlen($name)<=240 && !isset($seen[strtolower($name)])
                    && $zip->getExternalAttributesIndex($i,$os,$attr)
                    && in_array(($attr >> 16) & 0170000,[0,0100000],true)
                    && !$stat['encryption_method'] && $stat['size'] <= 300 * max(1,$stat['comp_size']));
                $seen[strtolower($name)] = true;
                if (in_array($name,['manifest.json','manifest.sig'],true)) {
                    self::check(($overhead += $stat['size']) <= 1048576);
                } else {
                    self::check(($total += $stat['size']) <= self::MAX && (bool)preg_match(
                        '~^(?:starter\.json|(?:theme|media)/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:php|json|css|js|png|webp|jpe?g|woff2?|ttf|otf|txt))$~D',$name));
                }
                $bytes = $zip->getFromIndex($i,$stat['size']+1);
                self::check(is_string($bytes) && strlen($bytes)===$stat['size']);
                $files[$name]=$bytes;
            }
        } finally { $zip->close(); }
        $raw = $files['manifest.json'] ?? '';
        $signature = base64_decode($files['manifest.sig'] ?? '', true);
        self::check($signature !== false && strlen($signature)===64 && base64_encode($signature)===$files['manifest.sig']);
        unset($files['manifest.json'],$files['manifest.sig']);
        $manifest = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        $source = $request['source'];
        self::check(array_keys($manifest)===['schema','kid','alg','meta','files']
            && $manifest['schema']==='batoi.press.package/2' && $manifest['alg']==='Ed25519'
            && sodium_crypto_sign_verify_detached($signature,hash('sha256',$raw),self::key($trust,$source,$manifest['kid'])));
        ksort($files,SORT_STRING);
        $hashes = array_map(static fn($body)=>hash('sha256',$body),$files);
        self::check($manifest['files']===$hashes && self::json($manifest)===$raw);
        $meta=$manifest['meta'];
        $theme=json_decode($files['theme/theme.json'],true,32,JSON_THROW_ON_ERROR);
        $starter=json_decode($files['starter.json'],true,48,JSON_THROW_ON_ERROR);
        $pins=self::pins();
        $checks=$meta['checks'] ?? [];
        self::check($meta['source']===$source && $theme['version']===$meta['version']
            && $meta['uif']==='4.2.0' && $theme['uif']['version']==='4.2.0' && $theme['uif']['runtime']==='press'
            && version_compare($version,$meta['press'],'>=') && version_compare($version,'5.0.0','<')
            && !array_diff(['uif','templates','responsive','accessibility','media','links'],array_keys($checks))
            && !array_filter($checks,static fn($v)=>$v!==true) && $starter['schema']===1);
        if ($source==='exchange') {
            $approved=self::EXCHANGE_THEMES[$theme['slug']]??null;
            self::check($approved!==null && $meta['publisher_uid']===self::PUBLISHER
                && $meta['slug']===$approved['slug'] && $meta['version']===$approved['version']
                && $meta['kit']===UifThemeKit::VERSION && $hashes===$pins[$approved['inventory']]
                && !array_diff(['block','reference','rights','target','admin','maps','content','mobile','desktop','approval'],array_keys($checks)));
        } else {
            self::check($theme['slug']===$meta['slug'] && preg_match('/^press-deploy-[a-z0-9][a-z0-9-]{0,78}$/D',$theme['slug'])===1
                && $theme['uif_theme_kit']===UifThemeKit::DESIGN && $meta['kit']===UifThemeKit::DESIGN
                && $meta['revision_uid']===$request['source_uid'] && $meta['application_uid']===$request['application_uid']
                && $meta['environment']===$request['environment'] && $meta['origin_hash']===hash('sha256',rtrim($base,'/'))
                && $meta['reviewed_digest']===hash('sha256',self::json($hashes)) && preg_match('/^[a-f0-9]{64}$/D',$meta['evidence_digest'])===1
                && ($checks['contrast'] ?? false) && !array_diff_assoc($pins['generated'],$hashes));
            self::check(($theme['assets']['styles'][0]['file']??null)==='css/theme.css'
                && ($theme['assets']['scripts'][0]['file']??null)==='js/theme.js'
                && count($theme['assets']['styles'])===1 && count($theme['assets']['scripts'])===1);
            $layout=json_decode($files['theme/presentation.json'],true,32,JSON_THROW_ON_ERROR);
            $css=$files['theme/assets/css/theme.css'];
            self::check(hash('sha256',preg_replace('/#[0-9a-fA-F]{6}/','#',$css,5))===$pins['css']);
            foreach (['primary','accent','ink','surface'] as $token) self::check(preg_match('/^#[a-f0-9]{6}$/iD',$layout['tokens'][$token])===1 && str_contains($css,$layout['tokens'][$token]));
            foreach ($starter['pages'] as $page) self::check(($layout['pages'][$page['slug']] ?? '')==='design-page-'.$page['slug']);
            $allowed=$pins['generated']+array_flip(['theme/theme.json','theme/presentation.json','theme/assets/css/theme.css','starter.json']);
            foreach ($starter['media'] as $image) {
                self::check(preg_match('~^media/[a-z][a-z0-9-]{0,47}\.(?:png|jpeg|webp)$~D',$image['file'])===1
                    && $image['url']==='/'.$image['file'] && in_array($image['rights'],['generated','owned','licensed','authorized'],true));
                $allowed[$image['file']]=true;
            }
            self::check(!array_diff_key($hashes,$allowed));
        }
        foreach ($starter['media'] as $image) {
            $bytes=$files[$image['file']];
            $size=@getimagesizefromstring($bytes);
            self::check(trim($image['alt'])!=='' && trim($image['rights'])!=='' && $size && $size[0]*$size[1]<=18000000
                && $size['mime']==='image/'.pathinfo($image['file'],PATHINFO_EXTENSION) && !str_contains($bytes,'<?php'));
        }
        return compact('theme','starter','files','manifest');
    }
}
