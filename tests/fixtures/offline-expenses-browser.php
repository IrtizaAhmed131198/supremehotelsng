<?php
// Read-only native expense pages and lookup preparation; no expenses are posted.
require dirname(__DIR__,2).'/vendor/autoload.php';$app=require dirname(__DIR__,2).'/bootstrap/app.php';
$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0 Chrome/130.0 Desktop';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();view()->share('errors',new Illuminate\Support\ViewErrorBag());
$actor=App\User::findOrFail((int)($argv[1]??1));Illuminate\Support\Facades\Auth::setUser($actor);
$request=Illuminate\Http\Request::create('http://localhost/supremehotelsng/public/expenses','GET',[],[],[],['SCRIPT_NAME'=>'/supremehotelsng/public/index.php','SCRIPT_FILENAME'=>public_path('index.php')]);
$request->setLaravelSession(app('session')->driver());$request->setUserResolver(fn()=>$actor);$request->session()->put('user',['id'=>$actor->id,'business_id'=>$actor->business_id,'language'=>$actor->language]);$request->session()->put('business',$actor->business);
$request->session()->put('currency',App\Currency::findOrFail($actor->business->currency_id)->only(['id','code','symbol','thousand_separator','decimal_separator']));
$request->session()->put('financial_year',app(App\Utils\BusinessUtil::class)->getCurrentFinancialYear($actor->business_id));
$result=App\Services\OfflinePos::invoke($request,function()use($request,$actor){
    $workspace=app(App\Services\OfflineWorkspace::class);$pages=[];foreach(['expenses'=>'index','expenses/create'=>'create']as $path=>$method)$pages[$path]=$workspace->sanitize($workspace->read($request,['path'=>$path,'controller'=>App\Http\Controllers\ExpenseController::class,'params'=>[]],$method));
    $modules=array_values(App\Services\OfflineExpenses::modules($actor));foreach($modules as &$module)unset($module['controller']);unset($module);$revision='browser-expenses-'.App\Services\OfflineWorkspace::VERSION;
    return['bundle'=>['revision'=>$revision,'pages'=>$pages,'expenses'=>App\Services\OfflineExpenses::templates($request),'modules'=>$modules,'errors'=>[]],'batches'=>$workspace->batch($request,['expenses'=>0],[]),
        'session'=>['userId'=>(string)$actor->id,'businessId'=>(string)$actor->business_id,'verifiedAt'=>now()->getTimestampMs(),'expiresAt'=>now()->addHours(8)->getTimestampMs(),'csrfToken'=>'','workspaceRevision'=>$revision,'workspaceLogin'=>'isolated-expenses-browser']];
});
file_put_contents(storage_path('app/offline-expenses-browser-fixture.json'),json_encode($result,JSON_THROW_ON_ERROR));echo json_encode(['records'=>count($result['batches']['expenses']['entries']),'categories'=>count($result['bundle']['expenses']['categories'])]),PHP_EOL;
