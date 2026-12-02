<?php
// Read-only inspection of native purchase forms and reference preparation.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/130.0 Desktop';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
view()->share('errors', new Illuminate\Support\ViewErrorBag());
$actor = App\User::findOrFail((int) ($argv[1] ?? 1)); Illuminate\Support\Facades\Auth::setUser($actor);
$request = Illuminate\Http\Request::create('http://localhost/supremehotelsng/public/purchases/create', 'GET', [], [], [], ['SCRIPT_NAME'=>'/supremehotelsng/public/index.php','SCRIPT_FILENAME'=>public_path('index.php')]);
$request->setLaravelSession(app('session')->driver()); $request->setUserResolver(fn () => $actor);
$request->session()->put('user', ['id'=>$actor->id,'business_id'=>$actor->business_id,'language'=>$actor->language]);
$request->session()->put('business', $actor->business);
$request->session()->put('currency', App\Currency::findOrFail($actor->business->currency_id)->only(['id','code','symbol','thousand_separator','decimal_separator']));
$result = App\Services\OfflinePos::invoke($request, function () use ($request,$actor) {
    $workspace=app(App\Services\OfflineWorkspace::class); $pages=[];
    foreach (['purchases/create'=>[App\Http\Controllers\PurchaseController::class,'create'], 'products/quick_add'=>[App\Http\Controllers\ProductController::class,'quickAdd']] as $path=>[$controller,$method]) $pages[$path]=$workspace->sanitize($workspace->read($request,['path'=>$path,'controller'=>$controller,'params'=>[]],$method));
    $batches=$workspace->batch($request,['purchase-data/products'=>0,'purchase-data/suppliers'=>0],[]);
    return ['pages'=>$pages,'batches'=>$batches,'quickRows'=>App\Services\OfflinePurchases::quickProductRows($actor)];
});
file_put_contents(storage_path('app/offline-purchases-browser-fixture.json'),json_encode($result,JSON_THROW_ON_ERROR));
echo json_encode(['batches'=>array_map(fn($batch)=>count($batch['entries']),$result['batches']),'unit_selects'=>preg_match_all('/<select[^>]*name="unit_id"[^>]*>/', $result['pages']['products/quick_add'])]),PHP_EOL;
