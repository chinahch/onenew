<?php
namespace App\Onenew { class ExitProbePayload { public static function build($core,$out){return ['outbound'=>$out];} } }
namespace {
function abort_unless($ok,$status,$message=''){if(!$ok)throw new \RuntimeException($message,$status);}
function abort_if($bad,$status,$message=''){abort_unless(!$bad,$status,$message);}
require dirname(__DIR__).'/app/Onenew/LandingLibrary/Compiler.php';
use App\Onenew\LandingLibrary\Compiler;
$resolve=fn($id)=>['enabled'=>true,'variants'=>['singbox'=>['tag'=>'draft','protocol'=>'socks','settings'=>['server'=>'example.test','server_port'=>1080]]]];
$bindings=[['landing_id'=>1,'global'=>false,'domains'=>['example.com','sub.example.com']],['landing_id'=>2,'global'=>true,'domains'=>[]]];
$value=Compiler::compile($bindings,'singbox',$resolve);
if($value['custom_routes']!==[['outbound'=>'landing_1','domain_suffix'=>['example.com','sub.example.com']],['outbound'=>'landing_2']])throw new \RuntimeException('ordered rule compilation failed');
$invalid=[array_reverse($bindings),[['landing_id'=>1,'global'=>false,'domains'=>['example.com']],['landing_id'=>2,'global'=>false,'domains'=>['sub.example.com']]],[$bindings[1],$bindings[1]],[['landing_id'=>1,'backup_landing_id'=>1,'global'=>true,'domains'=>[]]],[['landing_id'=>1,'backup_landing_id'=>0,'global'=>true,'domains'=>[]]]];
foreach($invalid as $v){try{Compiler::bindings($v);throw new \LogicException('invalid routing accepted');}catch(\RuntimeException $e){if($e instanceof \LogicException)throw $e;}}
$backupBindings=[['landing_id'=>1,'backup_landing_id'=>3,'global'=>false,'domains'=>['example.com']],['landing_id'=>2,'backup_landing_id'=>3,'global'=>true,'domains'=>[]]];
$primaryActive=Compiler::compile($backupBindings,'singbox',$resolve);
if(count($primaryActive['custom_outbounds'])!==3)throw new \RuntimeException('expected deduplicated primary+backup outbounds');
if($primaryActive['custom_routes']!==[['outbound'=>'landing_1','domain_suffix'=>['example.com']],['outbound'=>'landing_2']])throw new \RuntimeException('primary active routing failed');
$backupActive=Compiler::compile($backupBindings,'singbox',$resolve,[1=>'backup']);
if($backupActive['custom_routes']!==[['outbound'=>'landing_3','domain_suffix'=>['example.com']],['outbound'=>'landing_2']])throw new \RuntimeException('backup active routing failed');
$xrayBackup=Compiler::compile([['landing_id'=>1,'backup_landing_id'=>2,'global'=>true,'domains'=>[]]],'xray-caddy',fn($id)=>['enabled'=>true,'variants'=>['xray-caddy'=>['tag'=>'draft','protocol'=>'socks','settings'=>['servers'=>[['address'=>'example.test','port'=>1080]]]]]],[1=>'backup']);
if($xrayBackup['custom_routes']!==[['type'=>'field','outboundTag'=>'landing_2','network'=>'tcp,udp']])throw new \RuntimeException('xray backup active routing failed');
$directGlobal=Compiler::compile([['landing_id'=>1,'global'=>true,'domains'=>[]]],'singbox',$resolve,[1=>'direct']);
if(count($directGlobal['custom_outbounds'])!==1 || $directGlobal['custom_outbounds'][0]['tag']!=='landing_1')throw new \RuntimeException('direct global must keep primary outbound for probing');
if($directGlobal['custom_routes']!==[])throw new \RuntimeException('direct global must omit catch-all rule');
$directDomain=Compiler::compile([['landing_id'=>1,'global'=>false,'domains'=>['example.com']],['landing_id'=>2,'global'=>true,'domains'=>[]]],'singbox',$resolve,[1=>'direct']);
if($directDomain['custom_routes']!==[['outbound'=>'direct','domain_suffix'=>['example.com']],['outbound'=>'landing_2']])throw new \RuntimeException('direct domain routing failed');
$directIgnoredWithBackup=Compiler::compile([['landing_id'=>1,'backup_landing_id'=>2,'global'=>true,'domains'=>[]]],'singbox',$resolve,[1=>'direct']);
if($directIgnoredWithBackup['custom_routes']!==[['outbound'=>'landing_1']])throw new \RuntimeException('binding with backup must never fall back to direct');
$directDisabled=Compiler::compile([['landing_id'=>1,'fallback_to_direct'=>false,'global'=>true,'domains'=>[]]],'singbox',$resolve,[1=>'direct']);
if($directDisabled['custom_routes']!==[['outbound'=>'landing_1']])throw new \RuntimeException('binding with fallback_to_direct=false must stay on primary');
$directEnabled=Compiler::compile([['landing_id'=>1,'fallback_to_direct'=>true,'global'=>true,'domains'=>[]]],'singbox',$resolve,[1=>'direct']);
if($directEnabled['custom_routes']!==[])throw new \RuntimeException('binding with fallback_to_direct=true should fall back to direct');
echo "landing compiler: pass\n";
}
