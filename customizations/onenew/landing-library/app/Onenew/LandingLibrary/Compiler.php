<?php
namespace App\Onenew\LandingLibrary;

/** Produces the existing native node schema; never guesses a runtime from input. */
final class Compiler
{
    public static function bindings(array $bindings): array
    {
        abort_unless(array_is_list($bindings) && count($bindings)<=50,422,'落地绑定最多 50 项');
        $ids=[];$domains=[];$globals=0;
        foreach($bindings as $index=>$binding){
            abort_unless(is_array($binding) && !array_diff(array_keys($binding),['landing_id','backup_landing_id','fallback_to_direct','global','domains']) &&
                is_int($binding['landing_id']??null) && $binding['landing_id']>0 && is_bool($binding['global']??null) &&
                is_array($binding['domains']??null) && array_is_list($binding['domains']) && count($binding['domains'])<=500,422,'落地绑定格式无效');
            $fallbackToDirect=$binding['fallback_to_direct']??true;
            abort_unless(is_bool($fallbackToDirect),422,'落地失败切直连参数无效');
            $backup=$binding['backup_landing_id']??null;
            abort_unless($backup===null || (is_int($backup) && $backup>0),422,'备用落地格式无效');
            abort_if($backup!==null && $backup===$binding['landing_id'],422,'备用落地不能与主落地相同');
            abort_if(isset($ids[$binding['landing_id']]),422,'不能重复选择同一落地');$ids[$binding['landing_id']]=true;
            $globals+=(int)$binding['global'];abort_if($globals>1 || ($binding['global'] && $index!==count($bindings)-1),422,'全局落地只能设置一个并放在最后');
            abort_if($binding['global'] && $binding['domains'],422,'全局落地不能同时设置域名');
            abort_if(!$binding['global'] && !$binding['domains'],422,'请选择全局或填写域名');
            foreach($binding['domains'] as $domain){
                abort_unless(is_string($domain) && strlen($domain)<=253 && $domain===strtolower($domain) &&
                    preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$domain),422,'请填写小写域名后缀，不含协议、端口或通配符');
                foreach($domains as $previous=>$owner){
                    abort_if($owner!==$binding['landing_id'] && ($domain===$previous || str_ends_with($domain,'.'.$previous) || str_ends_with($previous,'.'.$domain)),422,'不同落地的域名规则重叠');
                }
                $domains[$domain]=$binding['landing_id'];
            }
        }
        return $bindings;
    }

    public static function compile(array $bindings,string $core,callable $resolve,array $activeRoles=[]): array
    {
        self::bindings($bindings);$outbounds=[];$emitted=[];$rules=[];$global=[];
        abort_unless(in_array($core,['singbox','xray','xray-caddy'],true),422,'节点内核未知');
        $emit=function(int $id,string $label)use($core,$resolve,&$outbounds,&$emitted): string {
            $tag='landing_'.$id;
            if(!isset($emitted[$tag])){
                $record=$resolve($id);
                abort_unless($record && $record['enabled'],422,$label.'不存在或已停用：'.$id);
                $out=$record['variants'][$core]??null;
                abort_unless(is_array($out),422,$label.' '.$id.' 缺少 '.$core.' 内核配置');
                if(($out['protocol']??null)==='tsubasa')$out=TsubasaBridge::compiledOutbound($id,$core,$tag);
                $out=\App\Onenew\ExitProbePayload::build($core,$out)['outbound'];
                $out['tag']=$tag;$outbounds[]=$out;$emitted[$tag]=true;
            }
            return $tag;
        };
        foreach($bindings as $binding){
            $primaryId=$binding['landing_id'];
            $primaryTag=$emit($primaryId,'落地');
            $backupId=$binding['backup_landing_id']??null;
            $backupTag=$backupId!==null?$emit($backupId,'备用落地'):null;
            $role=$activeRoles[$primaryId]??'primary';
            $fallbackToDirect=($binding['fallback_to_direct']??true)!==false;
            if($backupTag===null && $fallbackToDirect && $role==='direct'){
                // Keep primary outbound emitted for ongoing probes.
                // Global fallback omits the catch-all rule so traffic uses kernel default direct;
                // domain fallback explicitly targets built-in 'direct' so it doesn't fall into a global landing.
                if($binding['domains'])$rules[]=$core==='singbox'?['outbound'=>'direct','domain_suffix'=>$binding['domains']]:['type'=>'field','outboundTag'=>'direct','domain'=>array_map(fn($d)=>'domain:'.$d,$binding['domains'])];
                continue;
            }
            $activeTag=($backupTag!==null && $role==='backup')?$backupTag:$primaryTag;
            if($binding['domains'])$rules[]=$core==='singbox'?['outbound'=>$activeTag,'domain_suffix'=>$binding['domains']]:['type'=>'field','outboundTag'=>$activeTag,'domain'=>array_map(fn($d)=>'domain:'.$d,$binding['domains'])];
            if($binding['global'])$global[]=$core==='singbox'?['outbound'=>$activeTag]:['type'=>'field','outboundTag'=>$activeTag,'network'=>'tcp,udp'];
        }
        return ['custom_outbounds'=>$outbounds,'custom_routes'=>array_merge($rules,$global)];
    }
}
