<?php
// Invoked only by PoolReservationsTest against its own randomly named disposable database.
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$database=$argv[1]??'';
if(!preg_match('/^hms_pool_test_[a-f0-9]{16}$/D',$database))exit(2);
config(['database.default'=>'pool_test','database.connections.pool_test'=>array_replace(config('database.connections.mysql'),['database'=>$database,'prefix'=>'']), 'cache.default'=>'array']);
Illuminate\Support\Facades\DB::purge('pool_test');
app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
app()->instance(App\Utils\ModuleUtil::class,new class extends App\Utils\ModuleUtil {
    public function hasThePermissionInSubscription($business_id, $permission, $controller_name=null) { return true; }
});
$actor=App\User::findOrFail(10);auth()->setUser($actor);
$input=json_decode(stream_get_contents(STDIN),true);
if(!empty($input['worker_now'])){\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse($input['worker_now'],'UTC'));\Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($input['worker_now'],'UTC'));}
fwrite(STDOUT,"READY\n");fflush(STDOUT);
try {
    if(($input['worker_mode']??'reserve')==='operate'){
        app(Modules\Hms\Services\PoolReception::class)->run($actor,1,$input['booking_id'],$input);
        fwrite(STDOUT,'ok');
    }else{
        app(Modules\Hms\Services\PoolService::class)->reserve($actor,1,$input);
        fwrite(STDOUT,'reserved');
    }
} catch(Symfony\Component\HttpKernel\Exception\HttpException $e) { fwrite(STDOUT,(string)$e->getStatusCode()); }
catch(\Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage());exit(1);}
