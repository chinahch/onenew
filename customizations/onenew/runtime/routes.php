<?php
use Illuminate\Support\Facades\Route;
use App\Onenew\BatchUserDestroyController;
use App\Onenew\SubscriptionLogs;
Route::prefix('api/onenew/admin/subscription-logs')->middleware(['api','admin','throttle:90,1'])->group(function(){
    Route::get('/users',[SubscriptionLogs::class,'users']);Route::get('/',[SubscriptionLogs::class,'index']);
});
Route::post('/api/onenew/admin/users/batch-destroy',[BatchUserDestroyController::class,'destroy'])->middleware(['api','admin','throttle:30,1,batch-user-destroy']);
