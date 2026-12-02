<?php
// Read-only native adjustment pages and references. No stock operations are invoked.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/130.0 Desktop';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); view()->share('errors', new Illuminate\Support\ViewErrorBag());
$actor = App\User::findOrFail((int) ($argv[1] ?? 1)); Illuminate\Support\Facades\Auth::setUser($actor);
$request = Illuminate\Http\Request::create('http://localhost/supremehotelsng/public/stock-adjustments', 'GET', [], [], [], ['SCRIPT_NAME'=>'/supremehotelsng/public/index.php','SCRIPT_FILENAME'=>public_path('index.php')]);
$request->setLaravelSession(app('session')->driver()); $request->setUserResolver(fn () => $actor);
$request->session()->put('user', ['id'=>$actor->id,'business_id'=>$actor->business_id,'language'=>$actor->language]); $request->session()->put('business', $actor->business);
$request->session()->put('currency', App\Currency::findOrFail($actor->business->currency_id)->only(['id','code','symbol','thousand_separator','decimal_separator']));
$result = App\Services\OfflinePos::invoke($request, function () use ($request,$actor) {
    $workspace = app(App\Services\OfflineWorkspace::class); $pages = [];
    foreach (['stock-adjustments'=>'index','stock-adjustments/create'=>'create'] as $path=>$method) $pages[$path] = $workspace->sanitize($workspace->read($request, ['path'=>$path,'controller'=>App\Http\Controllers\StockAdjustmentController::class,'params'=>[]], $method));
    $modules = array_values(App\Services\OfflineStockAdjustments::modules($actor)); foreach ($modules as &$module) unset($module['controller']); unset($module);
    $revision = 'browser-adjustments-'.App\Services\OfflineWorkspace::VERSION;
    $bundle = ['revision'=>$revision, 'pages'=>$pages, 'stockAdjustments'=>App\Services\OfflineStockAdjustments::templates($actor), 'modules'=>$modules, 'errors'=>[]];
    return ['bundle'=>$bundle,'batches'=>$workspace->batch($request,['stock-adjustments'=>0,'stock-adjustments/products'=>0],[]),
        'session'=>['userId'=>(string)$actor->id,'businessId'=>(string)$actor->business_id,'verifiedAt'=>now()->getTimestampMs(),'expiresAt'=>now()->addHours(8)->getTimestampMs(),'csrfToken'=>'','workspaceRevision'=>$revision,'workspaceLogin'=>'isolated-adjustment-browser-test']];
});
file_put_contents(storage_path('app/offline-adjustments-browser-fixture.json'), json_encode($result,JSON_THROW_ON_ERROR));
echo json_encode(['counts'=>array_map(fn($batch)=>count($batch['entries']),$result['batches'])]),PHP_EOL;
