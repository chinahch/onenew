<?php
use App\Onenew\AdminRenewalController;
use App\Onenew\AdminUserDiscountController;
use App\Onenew\PortalController;
use Illuminate\Support\Facades\Route;
Route::prefix('api/onenew')->middleware(['api'])->group(function(){
    Route::get('invites/{code}',[PortalController::class,'verifyInvite'])->middleware('throttle:30,1');
    Route::post('register',[PortalController::class,'register'])->middleware('throttle:10,1');
    Route::prefix('user')->middleware('user')->group(function(){
        Route::get('me',[PortalController::class,'me']);
        Route::post('logout',[PortalController::class,'logout']);
        Route::get('subscription',[PortalController::class,'link']);
        Route::post('subscription-token',[PortalController::class,'rotate'])->middleware('throttle:5,1');
        Route::get('renewal-plan',[PortalController::class,'renewalPlan']);
        Route::get('orders',[PortalController::class,'orders']);
        Route::get('renewals',[PortalController::class,'orders']);
        Route::post('renewals',[PortalController::class,'renew'])->middleware('throttle:20,1');
        Route::post('renewals/{trade}/cancel',[PortalController::class,'cancel']);
        Route::get('ai-renew',[PortalController::class,'aiRenewHistory']);
        Route::post('ai-renew/discount-preview',[PortalController::class,'previewDiscount'])->middleware('throttle:30,1');
        Route::post('ai-renew',[PortalController::class,'aiRenew'])->middleware('throttle:6,1');
        Route::get('invite',[PortalController::class,'invite']);
        Route::post('invite',[PortalController::class,'createInvite'])->middleware('throttle:10,1');
        Route::get('usage',[PortalController::class,'usage']);
    });
    Route::prefix('admin/user-discounts')->middleware('admin')->group(function(){
        Route::get('/',[AdminUserDiscountController::class,'index']);
        Route::post('/',[AdminUserDiscountController::class,'store']);
        Route::post('{id}/revoke',[AdminUserDiscountController::class,'revoke']);
    });
    Route::prefix('admin/renewals')->middleware('admin')->group(function(){
        Route::get('/',[AdminRenewalController::class,'index']);
        Route::get('{id}/image',[AdminRenewalController::class,'image'])->whereNumber('id');
        Route::post('{id}/review',[AdminRenewalController::class,'review'])->whereNumber('id');
    });
});
