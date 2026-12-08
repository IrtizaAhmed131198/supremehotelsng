<?php
// Read-only rendering of the native HRM Sales Targets page for an isolated browser check.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/130.0 Desktop';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$actor = App\User::findOrFail((int) ($argv[1] ?? 1));
Illuminate\Support\Facades\Auth::setUser($actor);
$request = Illuminate\Http\Request::create('http://localhost/supremehotelsng/public/hrm/sales-target', 'GET', [], [], [], ['SCRIPT_NAME' => '/supremehotelsng/public/index.php', 'SCRIPT_FILENAME' => public_path('index.php')]);
$request->setLaravelSession(app('session')->driver()); $request->setUserResolver(fn () => $actor);
$request->session()->put('user', ['id' => $actor->id, 'business_id' => $actor->business_id, 'language' => $actor->language]);
$request->session()->put('business', $actor->business);
$request->session()->put('currency', App\Currency::findOrFail($actor->business->currency_id)->only(['id', 'code', 'symbol', 'thousand_separator', 'decimal_separator']));
$html = App\Services\OfflinePos::invoke($request, fn () => app(Modules\Essentials\Http\Controllers\SalesTargetController::class)->index()->render());
file_put_contents(storage_path('app/offline-hrm-sales-targets-browser-fixture.json'), json_encode(['html' => $html,
    'session' => ['userId' => (string) $actor->id, 'businessId' => (string) $actor->business_id, 'csrfToken' => 'isolated-browser-test',
        'verifiedAt' => now()->getTimestampMs(), 'expiresAt' => now()->addHours(8)->getTimestampMs()]], JSON_THROW_ON_ERROR));
echo 'Sales Targets page rendered.', PHP_EOL;
