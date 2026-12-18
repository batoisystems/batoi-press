<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/autoload.php';
foreach (['url','esc','date'] as $helper) require_once dirname(__DIR__).'/helpers/'.$helper.'.php';
try {
    $connector=new Batoi\Press\Application\DeliveryConnector(Batoi\Press\Core\Config::load(dirname(__DIR__,2)));
    echo $connector->work()." completion(s) delivered.\n";
} catch (Throwable) {
    fwrite(STDERR,"Check Theme Delivery credentials, private storage and site binding.\n");
    exit(1);
}
