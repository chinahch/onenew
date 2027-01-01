<?php
namespace App\Onenew\LandingLibrary;
use Illuminate\Support\Facades\DB;
/** Native save is the transaction boundary, including native after-commit observers. */
trait HasLandingBindings
{
    public function save(array $options=[])
    {
        return DB::transaction(function()use($options){
            // Serializes reference discovery against assignments/deletions, including null -> binding.
            if ($this->onenew_landing_bindings!==null || $this->getRawOriginal('onenew_landing_bindings')!==null || $this->onenew_pending_landing_bindings!==null || $this->getRawOriginal('onenew_pending_landing_bindings')!==null) Library::lock();
            return parent::save($options);
        });
    }
    public static function bootHasLandingBindings(): void
    {
        static::saving(function($node){
            if($node->exists && $node->isDirty('machine_id')){
                $bindings=$node->onenew_landing_bindings;
                if(!empty($bindings)){
                    Compiler::bindings($bindings);
                    $node->onenew_pending_landing_bindings=$bindings;
                    $node->onenew_landing_bindings=[];
                    $node->custom_outbounds=[];
                    $node->custom_routes=[];
                    return;
                }
                if(is_array($bindings)){
                    $node->onenew_pending_landing_bindings=null;
                }
            }
            if($node->onenew_landing_bindings===null)return;
            if($node->isDirty('onenew_landing_bindings') && !empty($node->onenew_landing_bindings)){
                $node->onenew_pending_landing_bindings=null;
            }elseif($node->isDirty('onenew_landing_bindings') && empty($node->onenew_landing_bindings)){
                $node->onenew_pending_landing_bindings=null;
            }
            if($node->isDirty(['onenew_landing_bindings','machine_id','parent_id','type','protocol_settings','custom_outbounds','custom_routes'])){
                $compiled=Library::compile($node);$node->custom_outbounds=$compiled['custom_outbounds'];$node->custom_routes=$compiled['custom_routes'];
            }
        });
        static::saved(function($node){
            if(class_exists(LandingFailover::class)){
                LandingFailover::syncForNode($node);
            }
            if(!empty($node->machine_id) && class_exists(\App\Onenew\Yamabiko\YamabikoService::class)){
                try{
                    \App\Onenew\Yamabiko\YamabikoService::notifyMachineLandingUpdated((int)$node->machine_id);
                }catch(\Throwable){}
            }
        });
    }
}

