<?php
declare(strict_types=1);
define('ZODEE_INTERNAL', true);
if (PHP_VERSION_ID < 80400) { http_response_code(503); exit('zod-enhanced requires PHP 8.4 or newer. Check the PHP version configured for this vhost.'); }
require __DIR__.'/_app/src/service.php';
require_once __DIR__.'/_app/src/api_catalog.php';
require_once __DIR__.'/_app/src/conquest_views.php';
security_headers();
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)??'/');
// PATH_INFO works on standard Apache PHP setups without rewrite rules.
if ($path === '/index.php') $path = '/';
elseif (str_starts_with($path, '/index.php/')) $path = substr($path, strlen('/index.php'));
$path = rtrim($path, '/') ?: '/';
$method=$_SERVER['REQUEST_METHOD']??'GET';$api=str_starts_with($path,'/api/')||in_array($path,['/matches','/healthz'],true);
$service=new ZodService();
$outputLevel=ob_get_level();
try {
    if ($api) {
        if (!in_array($method,['GET','HEAD'],true)) require_origin();
        $route=$method.' '.$path;
        $result=match($route) {
            'GET /api/conquest/map'=>conquest_native_map($_GET['planet']??'1'),
            'GET /healthz'=>['ok'=>(int)query('SELECT MAX(version) FROM schema_migrations')->fetchColumn()>=9],
            'POST /api/accounts'=>$service->register(json_input()),
            'POST /api/login'=>$service->login(json_input()),
            'POST /api/logout'=>$service->logout(),
            'POST /api/connect/start'=>$service->startNativeConnect(json_input()),
            'POST /api/connect/poll'=>$service->pollNativeConnect(json_input()),
            'POST /api/connect/cancel'=>$service->cancelNativeConnect(json_input()),
            'POST /api/server-auth/pair'=>$service->redeemServerPin(json_input()),
            'POST /api/server-auth/start'=>$service->serverAuthStart(json_input()),
            'POST /api/server-auth/approve'=>$service->approveServerAuth(json_input()),
            'POST /api/server-auth/poll'=>$service->serverAuthPoll(json_input()),
            'POST /api/server-auth/cancel'=>$service->serverAuthCancel(json_input()),
            'POST /api/server/maintenance-complete'=>$service->completeMaintenance(json_input()),
            'POST /api/server/moderation-status'=>$service->nativeModerationStatus(json_input()),
            'GET /api/server-preset'=>$service->exportPreset(is_string($_GET['server']??null)?$_GET['server']:'',is_string($_GET['name']??null)?$_GET['name']:''),
            'POST /api/server-preset/preview'=>$service->importPreset(json_input()),
            'POST /api/server-preset/import'=>$service->importPreset(json_input(),true),
            'POST /api/server/moderate'=>$service->hostModerate(json_input()),
            'GET /api/matches'=>$service->matchHistory(is_string($_GET['server']??null)?$_GET['server']:'',is_string($_GET['before']??null)?$_GET['before']:''),
            'GET /api/match'=>$service->matchDetails(is_string($_GET['id']??null)?$_GET['id']:''),
            'POST /api/server/health'=>$service->postServerHealth(json_input()),
            'GET /api/server/control'=>$service->serverControl(),
            'POST /api/server/control/ack'=>$service->acknowledgeServerCommands(json_input()),
            'GET /api/server-console'=>$service->serverConsole(is_string($_GET['server']??null)?$_GET['server']:''),
            'POST /api/server-console'=>$service->operateServer(json_input()),
            'GET /api/server-rotation'=>$service->rotationView(is_string($_GET['server']??null)?$_GET['server']:''),
            'POST /api/server-rotation/vote'=>$service->voteServerMap(json_input()),
            'GET /api/server/identity'=>$service->serverIdentity(),
            'GET /api/server/admins'=>$service->serverRoles(),
            'GET /api/my-servers'=>$service->ownedServers(),
            'POST /api/my-servers/admin'=>$service->manageServerAdmin(json_input()),
            'GET /api/admin'=>$service->moderation(),
            'POST /api/admin/actions'=>$service->moderate(json_input()),
            'POST /api/reports'=>$service->report(json_input()),
            'GET /api/community'=>$service->community(),
            'POST /api/community'=>$service->contact(json_input()),
            'GET /api/account/privacy'=>$service->preferences(),
            'POST /api/account/privacy'=>$service->setPreferences(json_input()),
            'GET /api/account/sessions'=>$service->sessions(),
            'POST /api/account/sessions'=>$service->revokeSession(json_input()),
            'POST /api/account/recovery-codes'=>$service->newRecoveryCodes(json_input()),
            'POST /api/recover'=>$service->recoverPassword(json_input()),
            'GET /api/creations'=>$service->creations(),
            'GET /api/me'=>$service->requireAccount(),
            'POST /api/account/password'=>$service->changePassword(json_input()),
            'GET /api/catalog'=>array_map(fn($entry)=>array_combine(['method','path','access','description','browsable'],$entry),api_catalog()),
            'GET /api/servers','GET /matches'=>$service->servers(),
            'POST /api/servers/heartbeat'=>$service->heartbeat(json_input()),
            'DELETE /api/servers/self'=>$service->removeServer(),
            'POST /api/tickets'=>$service->ticket(json_input()),
            'POST /api/tickets/redeem'=>$service->redeem(json_input()),
            'POST /api/results'=>$service->result(json_input()),
            'GET /api/leaderboard'=>$service->leaderboard(),
            'GET /api/statistics'=>['totals'=>$service->totals(),'maps'=>$service->maps(),'recent'=>$service->recent()],
            default=>fail(404,'Endpoint not found.'),
        };
        json_response($result,$route==='POST /api/accounts'?201:200);
    }
    if ($method==='POST' && $path==='/my-servers/pair') {
        require_csrf();
        $input = $_POST;
        unset($input['csrf']);
        $pairing = $service->createServerPin($input);
        require_once __DIR__.'/_app/src/views.php';
        page_header('my-servers', $service->currentAccount());
        ?><section class="shell section page-section">
            <h1>Pair <?=e($pairing['name'])?></h1>
            <p>Setup PIN <strong class="mono"><?=e($pairing['pin'])?></strong></p>
            <p>This PIN expires in 10 minutes and can be used once. Run the agent with <code>--pair</code> on the dedicated host and enter the PIN when prompted.</p>
            <?php if ($pairing['server'] !== ''): ?><p>Redeeming this PIN replaces the current host credential.</p><?php endif; ?>
            <a class="button" href="/my-servers">Back to My Servers</a>
        </section></main><?php
        page_footer();
        exit;
    }
    if($method==='GET'&&$path==='/server-presets/download'){$doc=$service->exportPreset(is_string($_GET['server']??null)?$_GET['server']:'',is_string($_GET['name']??null)?$_GET['name']:'');header('Content-Type: application/json');header('Content-Disposition: attachment; filename="zod-server-preset.json"');echo json_encode($doc,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);exit;}
    if($method==='POST'&&$path==='/server-presets'){require_csrf();$json=$_POST['document']??'';$upload=$_FILES['preset_file']??null;if(is_array($upload)&&($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){if(($upload['error']??1)!==UPLOAD_ERR_OK||($upload['size']??0)>32768||!is_uploaded_file($upload['tmp_name']??''))fail(400,'Invalid preset upload; maximum 32 KiB.');$json=file_get_contents($upload['tmp_name'],false,null,0,32769);}$_POST['document']=$json;if(!is_string($json)||strlen($json)>32768)fail(400,'Preset exceeds 32 KiB.');try{$doc=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){fail(400,'Invalid preset JSON.');}$input=['server'=>$_POST['server']??'','document'=>$doc];$preview=$service->importPreset($input,($_POST['action']??'')==='import');$_POST['preview_result']=$preview;$method='GET';}
    if($method==='POST'&&in_array($path,['/server-console','/server-rotation/vote'],true)){require_csrf();$data=$_POST;unset($data['csrf']);if(isset($data['configure_form'])){if(!is_array($data['rotation']??[])||!is_array($data['bots']??[]))fail(400,'Invalid rotation or bot selection.');$data['settings']=['rotation'=>array_values($data['rotation']??[]),'bots'=>array_map('intval',$data['bots']??[]),'difficulty'=>(int)($data['difficulty']??1),'speed'=>(int)($data['speed']??100),'voting'=>isset($data['voting'])];unset($data['configure_form'],$data['rotation'],$data['bots'],$data['difficulty'],$data['speed'],$data['voting']);}if(isset($data['settings'])&&is_string($data['settings'])){try{$data['settings']=json_decode($data['settings'],true,32,JSON_THROW_ON_ERROR);}catch(Throwable){fail(400,'Invalid settings JSON.');}}if(isset($data['delay']))$data['delay']=(int)$data['delay'];if(isset($data['minutes']))$data['minutes']=(int)$data['minutes'];if($path==='/server-console')$service->operateServer($data);else $service->voteServerMap($data);header('Location: '.route_url($path==='/server-console'?'/server-console':'/server-rotation').'?server='.rawurlencode($data['server']),true,303);exit;}
    if($method==='POST'&&$path==='/my-servers/admin'){require_csrf();$data=$_POST;unset($data['csrf']);$console=($data['return_console']??'')==='1';unset($data['return_console']);$service->manageServerAdmin($data);header('Location: '.route_url($console?'/server-console':'/my-servers').($console?'?server='.rawurlencode($data['server']):''),true,303);exit;}
    if($method==='POST'&&$path==='/server-auth/approve'){require_csrf();$data=$_POST;unset($data['csrf']);$service->approveServerAuth($data);require_once __DIR__.'/_app/src/views.php';page_header('my-servers',$service->currentAccount());echo '<section class="shell section"><h1>Server host authorized</h1><p>Return to your dedicated host. Manage administrators in <a href="'.e(route_url('/my-servers')).'">My servers</a>.</p></section>';page_footer();exit;}
    if($method==='POST'&&in_array($path,['/admin/action','/reports'],true)){require_csrf();$data=$_POST;unset($data['csrf']);if($path==='/admin/action')$service->moderate($data);else $service->report($data);header('Location: '.route_url($path==='/admin/action'?'/admin':'/account').'?message=Saved',true,303);exit;}
    if($method==='POST'&&$path==='/connect/approve'){
        require_csrf();$data=$_POST;unset($data['csrf']);$service->approveNativeConnect($data);
        require_once __DIR__.'/_app/src/views.php';page_header('connect',$service->currentAccount());echo '<section class="shell section"><h1>Connection approved</h1><p>Return to your game. It will receive a one-use ticket and connect automatically.</p></section>';page_footer();exit;
    }
    if($method==='GET'&&preg_match('~^/creations/(image|download)/([a-f0-9]{64})$~',$path,$asset))$service->creationFile($asset[2],$asset[1]==='image');
    if ($method==='POST' && str_starts_with($path,'/account/')) {
        require_csrf();
        $data=$_POST;unset($data['csrf']);$returnCode=$data['return_to']??'';$returnServer=$data['server_return_to']??'';unset($data['return_to'],$data['server_return_to']);
        switch($path) {
            case '/account/privacy':$data['allow_requests']=isset($data['allow_requests']);$data['show_online']=isset($data['show_online']);$service->setPreferences($data);$message='Privacy updated.';break;
            case '/account/contact':$service->contact($data);$message='Community settings updated.';break;
            case '/account/sessions':$service->revokeSession($data);$message='Session access updated.';break;
            case '/account/recover':$service->recoverPassword($data);$message='Password recovered. Sign in with the new password.';break;
            case '/account/recovery-codes':
                $codes=$service->newRecoveryCodes($data)['codes'];require_once __DIR__.'/_app/src/views.php';page_header('account',$service->currentAccount());
                echo '<section class="shell section"><h1>Save your recovery codes</h1><p>These are shown once. Keep them offline. Each code works once; generating a new set replaces the old set.</p><pre>'.e(implode("\n",$codes)).'</pre><a href="'.e(route_url('/account')).'">Return to account</a></section>';page_footer();exit;
            case '/account/login':$service->login($data);$message='Welcome back. You are signed in.';break;
            case '/account/register':$service->register($data);$message='Account created. Sign in to join a public server.';break;
            case '/account/logout':$service->logout();$message='You are signed out.';break;
            case '/account/password':$service->changePassword($data);$message='Password updated. Other website sessions are signed out.';break;
            default:fail(404,'Page not found.');
        }
        if(preg_match('/\A[A-F0-9]{12}\z/D',is_string($returnServer)?$returnServer:'')){header('Location: '.route_url($path==='/account/login'?'/server-auth':'/account').'?'.($path==='/account/login'?'code=':'server_connect=').$returnServer,true,303);exit;}
        if(preg_match('/\A[A-F0-9]{12}\z/D',is_string($returnCode)?$returnCode:'')){header('Location: '.route_url($path==='/account/login'?'/connect':'/account').'?'.($path==='/account/login'?'code=':'connect=').$returnCode,true,303);exit;}
        header('Location: '.route_url('/account').'?message='.rawurlencode($message),true,303);exit;
    }
    if ($method!=='GET' && $method!=='HEAD') fail(405,'Method not allowed.');
    require __DIR__.'/_app/src/views.php';
    render_page($path,$service);
} catch(ApiError $e) {
    // Discard partial page output before rendering the error response.
    while (ob_get_level()>$outputLevel) ob_end_clean();
    if ($api) json_response(['error'=>$e->getMessage()],$e->status);
    if ($method==='POST' && str_starts_with($path,'/account/')) {header('Location: '.route_url('/account').'?error='.rawurlencode($e->getMessage()).(isset($returnCode)&&is_string($returnCode)&&preg_match('/\A[A-F0-9]{12}\z/D',$returnCode)?'&connect='.$returnCode:'').(isset($returnServer)&&is_string($returnServer)&&preg_match('/\A[A-F0-9]{12}\z/D',$returnServer)?'&server_connect='.$returnServer:''),true,303);exit;}
    http_response_code($e->status);require_once __DIR__.'/_app/src/views.php';render_error($e->status,$e->getMessage());
} catch(Throwable $e) {
    // Discard partial page output before rendering the error response.
    while (ob_get_level()>$outputLevel) ob_end_clean();
    error_log('Zod web request failed: '.$e::class.' ['.$e->getCode().']');
    if ($api) json_response(['error'=>'Service temporarily unavailable. Please retry shortly.'],503);
    http_response_code(503);require_once __DIR__.'/_app/src/views.php';render_error(503,'The service is temporarily unavailable. Please try again shortly.');
}
