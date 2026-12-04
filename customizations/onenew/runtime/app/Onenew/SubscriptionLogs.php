<?php
namespace App\Onenew;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
final class SubscriptionLogs
{
    public function users(Request $r)
    {
        $p=$r->validate(['search'=>'sometimes|nullable|string|max:254']);
        if(!Schema::hasTable('v2_subscribe_log'))return response()->json(['data'=>[],'available'=>false]);
        $latest=DB::table('v2_subscribe_log')->select('user_id',DB::raw('MAX(created_at) as last_pull'))->groupBy('user_id');
        $q=DB::table('v2_user as u')->joinSub($latest,'logs','logs.user_id','=','u.id')->select('u.id','u.email','logs.last_pull');
        if(!empty($p['search']))$q->where('u.email','like','%'.$p['search'].'%');
        return response()->json(['data'=>$q->orderByDesc('logs.last_pull')->limit(50)->get(),'available'=>true])->header('Cache-Control','no-store');
    }
    public function index(Request $r)
    {
        $p=$r->validate(['user_id'=>'sometimes|nullable|integer|min:1|exists:v2_user,id','page'=>'sometimes|integer|min:1','search'=>'sometimes|nullable|string|max:254']);
        if(!Schema::hasTable('v2_subscribe_log'))return response()->json(['data'=>[],'total'=>0,'current_page'=>1,'last_page'=>1,'today_pulls'=>0,'today_users'=>0])->header('Cache-Control','no-store');
        $userId=!empty($p['user_id'])?(int)$p['user_id']:null;
        $daily=DB::table('v2_subscribe_log')
            ->when($userId!==null,fn($q)=>$q->where('user_id',$userId))
            ->select('id','user_id','ip','user_agent','created_at',
                DB::raw('COUNT(*) OVER (PARTITION BY user_id,ip,substr(created_at,1,10)) as pull_count'),
                DB::raw('ROW_NUMBER() OVER (PARTITION BY user_id,ip,substr(created_at,1,10) ORDER BY created_at DESC,id DESC) as daily_rank'));
        $q=DB::query()->fromSub($daily,'daily')
            ->leftJoin('v2_user as u','u.id','=','daily.user_id')
            ->where('daily.daily_rank',1)
            ->select('daily.id','daily.user_id','u.email as user_email','daily.ip','daily.user_agent','daily.created_at','daily.pull_count');
        if(!empty($p['search'])){
            $term='%'.$p['search'].'%';
            $q->where(fn($w)=>$w->where('daily.ip','like',$term)->orWhere('daily.user_agent','like',$term)->orWhere('u.email','like',$term));
        }
        $result=$q->orderByDesc('daily.created_at')->orderByDesc('daily.id')->paginate(20);
        $locator=app(IpRegion::class);
        $result->getCollection()->transform(function($row)use($locator){$details=$locator->cachedDetails($row->ip);$row->ip_region=$details['region'];$row->ip_isp=$details['isp'];return $row;});
        $today=now()->startOfDay();
        $todayQuery=DB::table('v2_subscribe_log')->where('created_at','>=',$today)->when($userId!==null,fn($q)=>$q->where('user_id',$userId));
        $payload=$result->toArray();
        $payload['today_pulls']=(int)(clone $todayQuery)->count();
        $payload['today_users']=(int)(clone $todayQuery)->distinct()->count('user_id');
        return response()->json($payload)->header('Cache-Control','no-store');
    }
}
