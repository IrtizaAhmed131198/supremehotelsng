<?php
// Read-only native Discounts fixture. No campaign, sale, price or stock writes.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/130.0 Desktop';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$actor = App\User::findOrFail((int) ($argv[1] ?? 1)); Illuminate\Support\Facades\Auth::setUser($actor);
$request = Illuminate\Http\Request::create('http://localhost/supremehotelsng/public/discount', 'GET', [], [], [], ['SCRIPT_NAME'=>'/supremehotelsng/public/index.php','SCRIPT_FILENAME'=>public_path('index.php')]);
$request->setLaravelSession(app('session')->driver()); $request->setUserResolver(fn () => $actor);
$request->session()->put('user', ['id'=>$actor->id,'business_id'=>$actor->business_id,'language'=>$actor->language]);
$request->session()->put('business', $actor->business);
$request->session()->put('currency', App\Currency::findOrFail($actor->business->currency_id)->only(['id','code','symbol','thousand_separator','decimal_separator']));
$result = App\Services\OfflinePos::invoke($request, function () use ($request,$actor) {
    $workspace=app(App\Services\OfflineWorkspace::class); $revision='browser-discounts-'.App\Services\OfflineWorkspace::VERSION;
    $page=$workspace->sanitize($workspace->read($request,['path'=>'discount','controller'=>App\Http\Controllers\DiscountController::class,'params'=>[]]));
    $modules=array_values(array_filter($workspace->modules($actor),fn($m)=>in_array($m['path'],['discount','discount/products'])));
    foreach($modules as &$module)unset($module['controller']);unset($module);
    $bundle=['revision'=>$revision,'pages'=>['discount'=>$page],'discounts'=>App\Services\OfflineDiscounts::templates($request),'modules'=>$modules,'errors'=>[]];
    $batches=$workspace->batch($request,['discount'=>0,'discount/products'=>0],[]);
    foreach($batches as &$batch)$batch['complete']=true;unset($batch);
    $table=$workspace->read($request,['path'=>'discount','controller'=>App\Http\Controllers\DiscountController::class,'params'=>[]],'index',[],['draw'=>1,'start'=>0,'length'=>100],true);
    return ['bundle'=>$bundle,'batches'=>$batches,'onlineTable'=>$table,'session'=>['userId'=>(string)$actor->id,'businessId'=>(string)$actor->business_id,'verifiedAt'=>now()->getTimestampMs(),'expiresAt'=>now()->addHours(8)->getTimestampMs(),'csrfToken'=>'','workspaceRevision'=>$revision,'workspaceLogin'=>'isolated-discounts-browser-test']];
});
file_put_contents(storage_path('app/offline-discounts-browser-fixture.json'),json_encode($result,JSON_THROW_ON_ERROR));
echo json_encode(['discounts'=>count($result['batches']['discount']['entries']),'products'=>count($result['batches']['discount/products']['entries'])]),PHP_EOL;
