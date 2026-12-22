<?php
// Standalone worker is restricted to the random disposable database created by its test.
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$database=$argv[1] ?? '';if(!preg_match('/^hms_photo_test_[a-f0-9]{16}$/D',$database))exit(2);
config(['database.default'=>'photo_worker','database.connections.photo_worker'=>array_replace(config('database.connections.mysql'),['database'=>$database,'prefix'=>'']),'cache.default'=>'array']);
Illuminate\Support\Facades\DB::purge('photo_worker');
app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse('2026-12-20 08:00','Asia/Karachi'));
$app->instance(App\Utils\ModuleUtil::class,new class extends App\Utils\ModuleUtil {public function hasThePermissionInSubscription($business_id,$permission,$type='modules'){return true;}});
$actor=App\User::findOrFail(10);$input=json_decode(stream_get_contents(STDIN),true);
fwrite(STDOUT,"READY\n");fflush(STDOUT);
try{$booking=app(Modules\Hms\Services\PhotographyBooking::class)->reserve($actor,1,$input);echo $booking->status;}
catch(Symfony\Component\HttpKernel\Exception\HttpException $e){echo $e->getStatusCode();}
