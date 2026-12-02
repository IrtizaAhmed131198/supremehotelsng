<?php
// Read-only native transfer pages and references. No stock operations are invoked.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/130.0 Desktop';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); view()->share('errors', new Illuminate\Support\ViewErrorBag());
$actor = App\User::findOrFail((int) ($argv[1] ?? 1)); Illuminate\Support\Facades\Auth::setUser($actor);
$request = Illuminate\Http\Request::create('http://localhost/supremehotelsng/public/stock-transfers', 'GET', [], [], [], ['SCRIPT_NAME'=>'/supremehotelsng/public/index.php','SCRIPT_FILENAME'=>public_path('index.php')]);
$request->setLaravelSession(app('session')->driver()); $request->setUserResolver(fn () => $actor);
$request->session()->put('user', ['id'=>$actor->id,'business_id'=>$actor->business_id,'language'=>$actor->language]); $request->session()->put('business', $actor->business);
$request->session()->put('currency', App\Currency::findOrFail($actor->business->currency_id)->only(['id','code','symbol','thousand_separator','decimal_separator']));
$result = App\Services\OfflinePos::invoke($request, function () use ($request,$actor) {
    $workspace = app(App\Services\OfflineWorkspace::class); $pages = [];
    foreach (['stock-transfers'=>'index','stock-transfers/create'=>'create'] as $path=>$method) $pages[$path] = $workspace->sanitize($workspace->read($request, ['path'=>$path,'controller'=>App\Http\Controllers\StockTransferController::class,'params'=>[]], $method));
    $modules = array_values(App\Services\OfflineStockTransfers::modules($actor)); foreach ($modules as &$module) unset($module['controller']); unset($module);
    $revision = 'browser-transfers-'.App\Services\OfflineWorkspace::VERSION;
    $bundle = ['revision'=>$revision, 'pages'=>$pages, 'stockTransfers'=>App\Services\OfflineStockTransfers::templates($actor), 'modules'=>$modules, 'errors'=>[]];
    return ['bundle'=>$bundle,'batches'=>$workspace->batch($request,['stock-transfers'=>0,'stock-transfers/products'=>0],[]),
        'session'=>['userId'=>(string)$actor->id,'businessId'=>(string)$actor->business_id,'verifiedAt'=>now()->getTimestampMs(),'expiresAt'=>now()->addHours(8)->getTimestampMs(),'csrfToken'=>'','workspaceRevision'=>$revision,'workspaceLogin'=>'isolated-transfer-browser-test']];
});
file_put_contents(storage_path('app/offline-transfers-browser-fixture.json'), json_encode($result,JSON_THROW_ON_ERROR));
echo json_encode(['counts'=>array_map(fn($batch)=>count($batch['entries']),$result['batches'])]),PHP_EOL;
