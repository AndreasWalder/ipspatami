<?php
/** SPDX-License-Identifier: GPL-2.0-or-later
 * Offline regression checks: actual SDK request/response/instance-intent classes;
 * the Symcon runtime and its global instance calls are stubbed.
 */
namespace Patami\IPS\IO {
    class IOModule {}
    // Symcon boundary stub for exercising the actual WebHook gateway.
    class WebHookIOModule extends IOModule {
        public $InstanceID = 7;
        public $properties = [];
        public $buffers = [];
        public $debug = [];
        public $fields = [];
        public $instanceInterfaceAvailable = true;
        public $booleanReads = 0;
        public $liveDebugInput = '';
        public $throwDuringDispatch = false;
        public function GetId() { return $this->InstanceID; }
        public function Debug(string $tag, string $message, array $data = null) {
            $this->debug[] = [$tag,$message,$data];
            return $this;
        }
        protected function DebugValue($tag,$message,array $data=null) { return $this->Debug((string)$tag,is_string($message)?$message:serialize($message),$data); }
        public function Create() {}
        public function RegisterPropertyBoolean($n,$v) { $this->properties[$n]=$v; }
        public function RegisterPropertyInteger($n,$v) { $this->properties[$n]=$v; }
        public function RegisterPropertyString($n,$v) { $this->properties[$n]=$v; }
        public function ReadPropertyBoolean($n) {
            $this->booleanReads++;
            if (!$this->instanceInterfaceAvailable) trigger_error('InstanceInterface is not available', E_USER_WARNING);
            return (bool)($this->properties[$n]??false);
        }
        protected function ProcessData() {
            $this->Debug('Incoming Request Data',$this->liveDebugInput);
            if ($this->throwDuringDispatch) throw new \RuntimeException('simulated dispatch failure');
        }
        public function ReadPropertyString($n) { return (string)($this->properties[$n]??''); }
        public function ReadPropertyInteger($n) { return (int)($this->properties[$n]??0); }
        public function GetBuffer($n) { return $this->buffers[$n]??''; }
        public function SetBuffer($n,$v) { $this->buffers[$n]=$v; }
        public function UpdateFormField($n,$f,$v) { $this->fields[$n][$f]=$v; }
        protected function GetConfigurationFormData() { return ['elements'=>[],'actions'=>[],'status'=>[]]; }
        protected function Configure() {}
    }
}
namespace Patami\IPS\I18N {
    class Translator { public static function Get($key) { return $key; } }
}
namespace Patami\IPS\Objects {
    class VariableProfiles {
        const TYPE_SWITCH='~Switch';
        public static function GetByName($name) {
            return new class {
                public function GetAssociationByValue($value) {
                    return new class { public function GetName() { return 'Aus'; } };
                }
            };
        }
    }
}
namespace Patami\IPS\System {
    class IPS {
        public static function GetInstance($id) {
            return ['ModuleInfo'=>['ModuleID'=>'{F14921A2-405D-4576-A389-95FB9A5CD730}'],'InstanceStatus'=>102];
        }
        public static function GetInstanceListByModuleId($id) { return $GLOBALS['instanceIds']??[42]; }
        public static function GetProperty($id,$name) { return $name==='IntentType'?1:46711; }
        public static function ScriptExists($id) { return $id===46711; }
        public static function SemaphoreEnter($name,$timeout) { return true; }
        public static function SemaphoreLeave($name) {}
    }
}
namespace {
    error_reporting(E_ALL & ~E_DEPRECATED);
    spl_autoload_register(function($class) {
        $path = __DIR__.'/../libs/'.str_replace('\\','/',$class).'.php';
        if (is_file($path)) require $path;
    });
    use Patami\IPS\Services\Alexa\Skills\Custom as SDK;
    class FakeIO extends \Patami\IPS\IO\IOModule implements SDK\IntentContainerInterface {
        public $audioId = 42;
        public $user = 'test-user';
        public function GetId() { return 7; }
        public function GetAllowedApplicationId() { return 'test-app'; }
        public function GetAllowedUserId() { return $this->user; }
        public function GetAudioEventIntentId() { return $this->audioId; }
        public function GetLaunchIntentId() { return 42; }
        public function GetLaunchIntentClassName() { return null; }
        public function GetIntentClassNames() { return []; }
        public function ReadIntentProperty(string $intentClass, string $name) { $GLOBALS['lastPropertyRead']=[$intentClass,$name]; return null; }
        public function Debug($tag, $message, array $data = null) {}
    }
    class GatewayIO extends SDK\WebHookIOModule {
        public function Dispatch($data) { return $this->ProcessRequest(json_encode($data)); }
        public function Form() { return $this->GetConfigurationFormData(); }
        public function DispatchHTTP() { return $this->ProcessData(); }
        public function GetLocale() { return 'de-DE'; }
    }
    function IPS_InstanceExists(int $id): bool { return $id===7; }
    function IPS_GetConfiguration(int $id): string {
        if (!empty($GLOBALS['unavailableConfig'])) return '{}';
        return json_encode($GLOBALS['gateway']->properties??[]);
    }
    function ACSIntent_GetParentId($id) { return in_array($id,[42,44],true) ? 7 : 99; }
    function ACSIntent_GetIntentName($id) { return $id===44 ? 'AMAZON.NextIntent' : 'GetHaus'; }
    function ACSIntent_TestLocalBridge($id,string $ticket): bool {
        if (!empty($GLOBALS['simulateSeparateRuntime'])) return false;
        return SDK\IntentBridgeProbe::Consume($ticket,(int)$id);
    }
    $calls = 0;
    $returnDirective = false;
    $directive = ['type'=>'AudioPlayer.Play','playBehavior'=>'ENQUEUE',
        'audioItem'=>['stream'=>['url'=>'https://example.invalid/audio','token'=>'dummy',
           'expectedPreviousToken'=>'previous','offsetInMilliseconds'=>0]]];
    // Exercise the actual exported receiver method with a minimal kernel/intent double.
    $receiverSource=file_get_contents(__DIR__.'/../Alexa Custom Skill Intent/module.php');
    $methodStart=strpos($receiverSource,'public function Execute(string $ticket)');
    $methodEnd=strpos($receiverSource,'    /** Passive check',$methodStart===false?0:$methodStart);
    check($methodStart!==false&&$methodEnd!==false&&$methodEnd>$methodStart,'scalar exported receiver');
    eval('class BridgeTestReceiver {
        public $InstanceID;
        public function __construct(int $id){$this->InstanceID=$id;}
        public function GetParentId(){return !empty($GLOBALS["bridgeWrongParent"])?99:ACSIntent_GetParentId($this->InstanceID);}
        public function GetIntentTypes(){return [1=>["className"=>BridgeTestAction::class]];}
        public function GetIntentType(){return 1;}
        '.substr($receiverSource,$methodStart,$methodEnd-$methodStart).'
    }');
    function ACSIntent_Execute(int $id,string $ticket) {
        $GLOBALS['lastExecutionTicket']=$ticket;
        if (!empty($GLOBALS['bridgeUnclaimed'])) return null;
        if (!empty($GLOBALS['bridgeBeforeThrow'])) throw new \RuntimeException('simulated before consume');
        if (!empty($GLOBALS['bridgeExpired'])) {
            $rp=new \ReflectionProperty(SDK\IntentExecutionBridge::class,'pending');
            $data=$rp->getValue();$data[$ticket]['expires']=microtime(true)-1;$rp->setValue(null,$data);
        }
        $receiver=new BridgeTestReceiver(!empty($GLOBALS['bridgeWrongReceiver'])?44:$id);
        return $receiver->Execute($ticket);
    }
    class BridgeTestAction {
        private $receiver;
        public static function Create($receiver){$obj=new self();$obj->receiver=$receiver;return $obj;}
        public function Execute(SDK\WebHookRequest $request) {
        $id=$this->receiver->InstanceID;
        if (isset($GLOBALS['expectedBridgeRequest'])) check($request===$GLOBALS['expectedBridgeRequest'],'original SDK object preserved');
        global $calls, $returnDirective, $directive;
        $calls++;
        $GLOBALS['lastHandler']=$id;
        $GLOBALS['lastIntent']=$request->GetIntentName();
        if (!empty($GLOBALS['throwHandler'])) throw new \RuntimeException('test action error');

        if (method_exists($request,'GetWidgetActionScriptId') && $request->GetWidgetActionScriptId()>0) {
            check($request->GetWidgetActionScriptId()===46711,'widget has trusted local action provenance');
            return SDK\TellResponse::CreatePlainText('widget test');
        }
        if ($request->IsAudioEvent()) {
            check($request->GetIntentName()==='GetHaus','callback intent selected');
            check($request->GetSessionId()===null,'sessionless request');
            if (!$returnDirective) return null;
            // Hausmusik's existing helper inspects json_encode before SetRequest.
            $answer=SDK\TellResponse::Create()->AddDirective($directive);
            $wire=json_decode(json_encode($answer),true);
            check($wire===['version'=>'1.0','response'=>['directives'=>[$directive]]],
                'pre-return serialization is sessionless');
            return $answer;
        }
        return SDK\TellResponse::Create()->AddDirective(['type'=>'Alexa.Presentation.APL.RenderDocument']);
    }
    }
    function check($condition,$name) {
        if (!$condition) throw new \RuntimeException('FAIL: '.$name);
    }
    function rejects(callable $fn,$name) {
        $caught=false;
        try {$fn();} catch (\Throwable $e) {$caught=true;}
        check($caught,$name);
    }
    $io=new FakeIO();
    $sampleIntent=SDK\Intents\Amazon\CancelIntent::Create($io);
    $sampleIntent->ReadProperty('Enabled');
    check($GLOBALS['lastPropertyRead']===[get_class($sampleIntent),'Enabled'],'property read uses actual intent class name instead of PHP object');
    $base=['version'=>'1.0','context'=>['System'=>[
        'application'=>['applicationId'=>'test-app'],'user'=>['userId'=>'test-user'],
        'device'=>['deviceId'=>'amzn1.ask.device.'.str_repeat('A',156)]]],
        'request'=>['type'=>'AudioPlayer.PlaybackStarted',
            'requestId'=>'amzn1.echo-api.request.aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'locale'=>'de-DE','timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),'token'=>'test-token']];
    $process=function($data) use ($io) {
        $request=new SDK\WebHookRequest($io,$data,'de-DE');
        $GLOBALS['expectedBridgeRequest']=$request;
        try{return $request->Process();}finally{unset($GLOBALS['expectedBridgeRequest']);}
    };
    foreach (SDK\WebHookRequest::AUDIO_EVENT_TYPES as $type) {
        $event=$base; $event['request']['type']=$type;
        $r=$process($event);
        check($r->GetText()==='{"version":"1.0","response":{}}',$type.' null response accepted');
    }
    check($calls===9,'all 9 events dispatched once');
    $ticket=$GLOBALS['lastExecutionTicket'];
    rejects(function()use($ticket){ACSIntent_Execute(42,$ticket);},'consumed execution ticket cannot be replayed');
    rejects(function(){ACSIntent_Execute(42,'{"request":{}}');},'raw JSON cannot bypass gateway');
    foreach(['bridgeUnclaimed','bridgeBeforeThrow','bridgeWrongReceiver','bridgeWrongParent','bridgeExpired'] as $fault){
        $GLOBALS[$fault]=true;
        rejects(function()use($process,$base){$process($base);},'execution ticket fails closed: '.$fault);
        unset($GLOBALS[$fault]);
        $ticket=$GLOBALS['lastExecutionTicket'];
        rejects(function()use($ticket){ACSIntent_Execute(42,$ticket);},'failed execution ticket cannot be retried: '.$fault);
        check($calls===9,'no action for failed ticket: '.$fault);
    }
    $rp=new \ReflectionProperty(SDK\IntentExecutionBridge::class,'pending');
    check($rp->getValue()===[],'execution registry cleaned after success and exceptions');
    $returnDirective=true;
    $event=$base; $event['request']['type']='AudioPlayer.PlaybackNearlyFinished';
    $r=$process($event);
    check($r->GetData()['response']['directives']===[$directive],'enqueue response');
    $io->audioId=0; $old=$calls;
    check($process($base)->GetText()==='{"version":"1.0","response":{}}','opt-out empty');
    check($calls===$old,'disabled does not dispatch');
    $io->audioId=43;
    rejects(function() use($process,$base){$process($base);},'foreign parent rejected');
    $io->audioId=42;
    $bad=$base; $bad['context']['System']['application']['applicationId']='wrong';
    rejects(function() use($process,$bad){$process($bad);},'wrong application');
    $bad=$base; $bad['context']['System']['user']['userId']='wrong';
    rejects(function() use($process,$bad){$process($bad);},'wrong user');
    $io->user='';
    rejects(function() use($process,$base){$process($base);},'empty configured user');
    $io->user='test-user';
    $bad=$base; $bad['session']['application']['applicationId']='wrong';
    rejects(function() use($process,$bad){$process($bad);},'conflicting IDs');
    $bad=$base; $bad['request']['type']='AudioPlayer.Unknown';
    rejects(function() use($process,$bad){$process($bad);},'unlisted type');
    $bad=$base; $bad['request']['type']='IntentRequest';
    $bad['request']['intent']=['name'=>'GetHaus'];
    rejects(function() use($process,$bad){$process($bad);},'normal intent still requires session');
    $bad['session']=['sessionId'=>'amzn1.echo-api.session.aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        'application'=>['applicationId'=>'test-app'],'user'=>['userId'=>'test-user'],'attributes'=>[]];
    $r=$process($bad);
    check(!empty($r->GetData()['response']['shouldEndSession']),'normal intent still has session metadata');
    check($r->GetData()['response']['directives'][0]['type']==='Alexa.Presentation.APL.RenderDocument',
        'ordinary APL directive preserved');
    check(!SDK\Response::Create()->IsAudioEventResponse(),'audio response scope does not leak');
    // Actual gateway, with new functionality disabled: the previous request path still works.
    $gateway=new GatewayIO();
    $gateway->Create();
    $gateway->properties['ApplicationID']='test-app';
    $gateway->properties['UserID']='test-user';
    $gateway->properties['LaunchIntentID']=42;
    $gateway->properties['AudioEventIntentID']=42;
    $beforeProbe=$calls;
    $probe=json_decode($gateway->TestIntentBridge(),true);
    check($probe['result']==='shared_runtime'&&$probe['deviceActions']===0&&$calls===$beforeProbe,'probe does not dispatch an action');
    $GLOBALS['simulateSeparateRuntime']=true;
    check(json_decode($gateway->TestIntentBridge(),true)['result']==='not_shared'&&$calls===$beforeProbe,'separate runtime detected without action');
    $GLOBALS['simulateSeparateRuntime']=false;
    $gateway->properties['WidgetEventIntentID']=43;
    check(json_decode($gateway->TestIntentBridge(),true)['result']==='no_valid_intent'&&$calls===$beforeProbe,'foreign intent cannot be probed');
    $gateway->properties['WidgetEventIntentID']=0;
    $ticket=SDK\IntentBridgeProbe::Begin(42);
    check(!SDK\IntentBridgeProbe::Consume($ticket,43)&&SDK\IntentBridgeProbe::Consume($ticket,42)&&!SDK\IntentBridgeProbe::Consume($ticket,42),'probe target-bound and single-use');
    SDK\IntentBridgeProbe::Close($ticket);
    check(!SDK\IntentBridgeProbe::Consume('invalid',42),'malformed probe refused');
    $old=$calls;
    $r=$gateway->Dispatch($bad);
    check($calls===$old+1 && $r->HasDirective('Alexa.Presentation.APL.RenderDocument'),'gateway legacy intent');
    $diag=json_decode($gateway->GetGatewayDiagnostics(),true);
    check($diag['events'][0]['routes'][0]['id']===42,'gateway records actual instance');
    check($diag['events'][0]['signature']==='not_checked','compatibility mode untouched');
    check(!str_contains($gateway->GetGatewayDiagnostics(),'test-user'),'gateway does not expose identity');
    check($diag['intents'][0]['action']===46711,'inventory action ID');
    check(in_array('missing',array_column($diag['intents'],'status'),true),'inventory missing audio intents');
    check(is_array($gateway->Form()['elements']),'form builds');
    $gateway->RefreshGatewayDiagnostics();
    check(isset($gateway->fields['GatewayDiagnosticJson']['value']),'diagnosis refresh');
    $gateway->properties['GatewaySignatureMode']=1;
    $_SERVER=[];
    $old=$calls;
    $gateway->Dispatch($bad);
    check($calls===$old+1,'observe mode preserves legacy route with missing signature');
    $gateway->properties['GatewaySignatureMode']=2;
    $old=$calls;
    $gateway->Dispatch($bad);
    check($calls===$old && http_response_code()===400,'enforce mode rejects unsigned');
    $gateway->properties['GatewaySignatureMode']=0;
    $gateway->Dispatch($base);
    check($calls===$old,'unsigned audio callback rejected');
    $gateway->Debug('Incoming Request Data',json_encode($bad));
    check(!str_contains(json_encode(end($gateway->debug)),'test-user'),'raw debug sanitized');
    // Simulate Symcon reflecting/reloading a module before its instance interface is available.
    $gateway->instanceInterfaceAvailable=false;
    $before=$gateway->booleanReads;
    $warnings=[];
    set_error_handler(static function($severity,$message)use(&$warnings){$warnings[]=$message;return true;});
    try {
        $gateway->Debug('Incoming Request Data',json_encode($bad),['secret'=>'test-user']);
    } finally { restore_error_handler(); }
    check($gateway->booleanReads===$before&&$warnings===[],'reload debug never reads instance properties');
    check(!str_contains(json_encode(end($gateway->debug)),'test-user'),'reload debug remains redacted');
    $gateway->instanceInterfaceAvailable=true;
    $gateway->liveDebugInput=json_encode($bad);
    $gateway->properties['ProtectGatewayDebug']=false;
    $before=$gateway->booleanReads;
    $gateway->DispatchHTTP();
    check($gateway->booleanReads===$before,'live debug preference is read without InstanceInterface');
    check(str_contains(json_encode(end($gateway->debug)),'test-user'),'explicit local raw debug applies only in live request');
    $gateway->Debug('Incoming Request Data',json_encode($bad));
    check(!str_contains(json_encode(end($gateway->debug)),'test-user'),'debug restored to protected after live request');
    $gateway->throwDuringDispatch=true;
    rejects(function()use($gateway){$gateway->DispatchHTTP();},'simulated HTTP dispatch error');
    $gateway->throwDuringDispatch=false;
    $gateway->Debug('Incoming Request Data',json_encode($bad));
    check(!str_contains(json_encode(end($gateway->debug)),'test-user'),'debug restored to protected after exception');
    $GLOBALS['unavailableConfig']=true;
    $gateway->DispatchHTTP();
    check(!str_contains(json_encode(end($gateway->debug)),'test-user'),'missing config fails protected even if last live preference was raw');
    $GLOBALS['unavailableConfig']=false;
    $gateway->properties['ProtectGatewayDebug']=true;
    $gateway->DispatchHTTP();
    check(!str_contains(json_encode(end($gateway->debug)),'test-user'),'enabled live debug protection retained');
    check(json_decode($gateway->GetGatewayDiagnostics(),true)['build']===8,'hotfix build visible in diagnosis');
    $info=SDK\GatewayDiagnostics::RequestInfo($bad);
    check($info['intent']==='GetHaus' && $info['session'],'request structural summary');
    check(!str_contains(json_encode($info),'test-token'),'no request tokens');
    check(SDK\GatewayDiagnostics::MatchesIdentity($bad,'test-app','test-user',true),'identity check');
    $conflict=$bad; $conflict['context']['System']['user']['userId']='wrong';
    check(!SDK\GatewayDiagnostics::MatchesIdentity($conflict,'test-app','test-user',true),'conflicting identity');
    $history=[];
    for($i=0;$i<65;$i++) $history=SDK\GatewayDiagnostics::Append($history,['i'=>$i]);
    check(count($history)===60 && $history[0]['i']===5,'bounded history');
    $next=$bad;
    $next['request']['intent']['name']='AMAZON.NextIntent';
    $next['context']['AudioPlayer']=['token'=>'iah-audio-test'];
    check(SDK\GatewayDiagnostics::IsVoiceCandidate($next),'voice candidate');
    $noToken=$next; unset($noToken['context']['AudioPlayer']);
    check(!SDK\GatewayDiagnostics::IsVoiceCandidate($noToken),'no token no fallback');
    $stop=$next; $stop['request']['intent']['name']='AMAZON.StopIntent';
    check(!SDK\GatewayDiagnostics::IsVoiceCandidate($stop),'stop not rerouted');
    $gateway->properties['AudioVoiceFallback']=true;
    $gateway->Dispatch($next);
    check($calls===$old,'unsigned fallback never dispatched');
    $apl=$bad; $apl['request']['type']='Alexa.Presentation.APL.UserEvent';
    $apl['request']['arguments']=['GetHaus','test'];
    $gateway->properties['APLEventIntentID']=42;
    $gateway->Dispatch($apl);
    check($calls===$old,'unsigned explicit APL rejected');
    $gateway->properties['APLEventIntentID']=0;
    $r=SDK\Response::Create()->AddAPLExecuteCommands([['type'=>'Idle']], 'doc1');
    check($r->HasDirective('Alexa.Presentation.APL.ExecuteCommands'),'APL helper');
    $r->AddAudioPlayerPlay('https://example.invalid/audio','track','ENQUEUE',0,'previous');
    check($r->GetDirectives()[1]['audioItem']['stream']['expectedPreviousToken']==='previous','enqueue helper');
    rejects(function(){SDK\Response::Create()->AddAudioPlayerPlay('https://example.invalid/audio','track','ENQUEUE');},'enqueue missing token');
    rejects(function(){SDK\Response::Create()->AddAudioPlayerPlay('http://example.invalid/audio','track');},'non HTTPS stream');
    $request=new SDK\WebHookRequest($io,$next,'de-DE');
    check($request->GetRequestedIntentName()==='AMAZON.NextIntent' && $request->GetAudioPlayerContext()['token']==='iah-audio-test','request getters');
    $r=SDK\Response::Create()->AsAudioEventResponse()->AddDirective(['type'=>'Alexa.Presentation.APL.RenderDocument']);
    check($r->GetText()==='{"version":"1.0","response":{}}','non-audio callback directives removed');
    $v=SDK\AudioRequestVerifier::class;
    check($v::ValidCertificateUrl('https://s3.amazonaws.com/echo.api/echo-api-cert-5.pem'),'official cert URL');
    foreach (['http://s3.amazonaws.com/echo.api/a.pem','https://s3.amazonaws.com.evil.invalid/echo.api/a.pem',
        'https://s3.amazonaws.com/echo.api/../bad.pem','https://s3.amazonaws.com/echo.api/a.pem?x=1',
        'https://s3.amazonaws.com:80/echo.api/a.pem','https://s3.amazonaws.com/echo.api/%2e%2e.pem'] as $url) {
        check(!$v::ValidCertificateUrl($url),'reject URL '.$url);
    }
    check($v::FreshTimestamp(gmdate('Y-m-d\TH:i:s\Z'),time()),'timestamp fresh');
    check(!$v::FreshTimestamp(gmdate('Y-m-d\TH:i:s\Z',time()-151),time()),'expired timestamp');
    rejects(function() use($v,$base){$v::Verify(json_encode($base),$base,[]);},'missing signature headers');
    // Real OpenSSL certificate verification using a temporary local test CA.
    $dir=sys_get_temp_dir().'/patami-test-'.bin2hex(random_bytes(6));
    mkdir($dir,0700);
    try {
        $cfg=$dir.'/openssl.cnf';
        file_put_contents($cfg,"[req]\ndistinguished_name=dn\n[dn]\n[ca_ext]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n[leaf_ext]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nsubjectAltName=DNS:echo-api.amazon.com\n[wrong_ext]\nbasicConstraints=critical,CA:FALSE\nsubjectAltName=DNS:wrong.invalid\n");
        $opts=['config'=>$cfg,'private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA,'digest_alg'=>'sha256'];
        $caKey=openssl_pkey_new($opts);
        $caCsr=openssl_csr_new(['commonName'=>'Test CA'],$caKey,$opts);
        $ca=openssl_csr_sign($caCsr,null,$caKey,1,$opts+['x509_extensions'=>'ca_ext']);
        openssl_x509_export_to_file($ca,$dir.'/ca.pem');
        $key=openssl_pkey_new($opts);
        $csr=openssl_csr_new(['commonName'=>'Test signer'],$key,$opts);
        $leaf=openssl_csr_sign($csr,$ca,$caKey,1,$opts+['x509_extensions'=>'leaf_ext']);
        openssl_x509_export($leaf,$pem);
        openssl_x509_export($ca,$capem);
        $body='{"example":"original"}';
        openssl_sign($body,$sig,$key,OPENSSL_ALGO_SHA256);
        $v::VerifyCertificateAndSignature($body,$sig,$pem.$capem,$dir.'/ca.pem');
        // Verified end-to-end gateway calls; no external request required.
        $url='https://s3.amazonaws.com/echo.api/test.pem';
        $cache=['url'=>$url,'pem'=>$pem.$capem,'until'=>time()+60];
        $gateway->properties['AudioEventCAFile']=$dir.'/ca.pem';
        $gateway->SetBuffer('AlexaSigningCertificate',json_encode($cache));
        $signed=function($data) use($key,$url,$gateway){
            openssl_sign(json_encode($data),$sig,$key,OPENSSL_ALGO_SHA256);
            $_SERVER=['HTTP_SIGNATURECERTCHAINURL'=>$url,'HTTP_SIGNATURE_256'=>base64_encode($sig)];
            return $gateway->Dispatch($data);
        };
        $old=$calls;
        $r=$signed($next);
        check($calls===$old+1 && $GLOBALS['lastHandler']===42 && $GLOBALS['lastIntent']==='AMAZON.NextIntent','signed voice fallback preserves intent name');
        check(!$gateway->IsGatewaySignatureVerified(),'verification reset after request');
        $GLOBALS['instanceIds']=[42,44];
        $r=$signed($next);
        check($calls===$old+2 && $GLOBALS['lastHandler']===44,'explicit voice intent takes precedence');
        $GLOBALS['instanceIds']=[42];
        $gateway->properties['AudioVoiceFallback']=false;
        $signed($next);
        check($calls===$old+2,'explicit opt-out');
        $gateway->properties['APLEventIntentID']=42;
        $signed($apl);
        check($calls===$old+3 && $GLOBALS['lastHandler']===42,'configured signed APL routed');
        $GLOBALS['throwHandler']=true;
        $signed($apl);
        $GLOBALS['throwHandler']=false;
        check($calls===$old+4,'explicit APL never executes action twice');
        $ticket=$GLOBALS['lastExecutionTicket'];
        rejects(function()use($ticket){ACSIntent_Execute(42,$ticket);},'action exception cannot be replayed');
        check($calls===$old+4,'no duplicate action after exception');
        $gateway->properties['APLEventIntentID']=43;
        $signed($apl);
        check($calls===$old+4,'explicit APL refuses other webhook');
        $gateway->properties['APLEventIntentID']=0;
        $gateway->properties['GatewaySignatureMode']=2;
        $signed($bad);
        check($calls===$old+5,'strict mode signed legacy intent');
        $returnDirective=true;
        $signed($event);
        check($calls===$old+6,'signed background audio accepted');
        $notification=$base;
        $notification['request']['type']='System.ExceptionEncountered';
        $notification['request']['error']=['type'=>'INVALID_RESPONSE','message'=>'private-text'];
        $res=$signed($notification);
        check($calls===$old+6 && $res->GetText()==='{"version":"1.0","response":{}}','signed error notification no action');
        check(!str_contains($gateway->GetGatewayDiagnostics(),'private-text'),'error message not exposed');

        // Widget lifecycles and widget APL are a dedicated, signed path, never a speech intent fallback.
        $gateway->properties['GatewaySignatureMode']=0;
        $gateway->properties['WidgetEventIntentID']=42;
        $widget=$base;
        $widget['request']['type']='Alexa.DataStore.PackageManager.UsagesInstalled';
        unset($widget['request']['token']);
        $widget['request']['payload']=['packageId'=>'IAHJalousien','usages'=>[]];
        $before=$calls;
        $_SERVER=[];
        $gateway->Dispatch($widget);
        check($calls===$before,'unsigned widget rejected even in compatibility mode');
        $res=$signed($widget);
        check($calls===++$before && $res->GetText()==='{"version":"1.0","response":{}}','signed sessionless installation dispatched silently');
        $pair=$widget;
        $pair['request']['type']='Alexa.Presentation.APL.UserEvent';
        $pair['request']['arguments']=['iahWidgetV1','blinds','pair'];
        unset($pair['request']['payload']);
        $res=$signed($pair);
        check($calls===++$before && $res->GetText()==='{"version":"1.0","response":{}}','sessionless pair is accepted silently');
        $pair['session']=$bad['session'];
        $res=$signed($pair);
        check($calls===++$before && isset($res->GetData()['response']['outputSpeech']),'real session pair permits speech');
        foreach(['home','webfront','tile'] as $target){
            $general=$pair;
            $general['request']['arguments']=['iahWidgetV1','general',$target];
            $res=$signed($general);
            check($calls===++$before && isset($res->GetData()['response']['outputSpeech']),'general session '.$target);
            unset($general['session']);
            $signed($general);
            check($calls===$before,'no session rejected '.$target);
        }
        $general=$pair;
        $general['request']['arguments']=['iahWidgetV1','general','unknown'];
        $signed($general);
        check($calls===$before,'unknown navigation rejected');
        foreach(['allowed','blocked','failed','manual'] as $feedback){
            $local=$pair;
            $local['request']['token']='iah-local-'.str_repeat('a',32);
            $local['request']['arguments']=['iahWidgetV1','general','tile',$feedback];
            $signed($local);check($calls===++$before,'browser feedback '.$feedback);
            unset($local['request']['token']);
            $signed($local);check($calls===$before,'missing browser token');
        }
        $local['request']['token']='iah-local-'.str_repeat('b',32);
        $local['request']['arguments'][3]='http://example.invalid';
        $signed($local);check($calls===$before,'arbitrary browser target denied');
        $rule=$pair;unset($rule['session']);
        $rule['request']['arguments']=['iahWidgetV1','blinds','rule','OG',0,str_repeat('a',64)];
        $res=$signed($rule);
        check($calls===++$before && $res->GetText()==='{"version":"1.0","response":{}}','verified INLINE rule is dispatched once and silent');
        check($gateway->GetWidgetActionContractVersion()===2,'extended widget capability advertised');
        foreach (array('OG','EG','ALL') as $floor) foreach(array(3,4,5) as $index) {
            $extended=$rule;$extended['request']['arguments'][3]=$floor;$extended['request']['arguments'][4]=$index;
            $result=$signed($extended);
            check($calls===++$before&&$result->GetText()==='{"version":"1.0","response":{}}','signed extended blind action '.$floor.' '.$index);
        }
        foreach(array(array('blinds','MODE',3),array('blinds','KG',5),array('blinds','OG',6),array('lights','EG',3),array('lights','MODE',0),array('blinds','EG','3')) as $badAction){
            $invalid=$rule;$invalid['request']['arguments'][1]=$badAction[0];$invalid['request']['arguments'][3]=$badAction[1];$invalid['request']['arguments'][4]=$badAction[2];
            $signed($invalid);check($calls===$before,'extended rule scope and integer index enforced');
        }
        $invalid=$rule;$invalid['request']['arguments'][5]='invalid';
        $signed($invalid);check($calls===$before,'invalid rule hash not routed');
        $invalid=$pair;$invalid['session']['sessionId']='invalid';
        $signed($invalid);check($calls===$before,'malformed supplied session rejected, not substituted');
        $invalid=$pair;unset($invalid['session']);$invalid['request']['arguments']=['iahWidgetV1','music','resume'];
        $signed($invalid);check($calls===$before,'sessionless music cannot advance playback');
        $invalid=$widget;$invalid['context']['System']['application']['applicationId']='not-allowed';
        $signed($invalid);check($calls===$before,'wrong skill not dispatched');
        $foreign=$widget;$foreign['context']['System']['user']['userId']='not-allowed';
        $signed($foreign);check($calls===$before,'foreign identity not dispatched');
        $foreign=$widget;$foreign['request']['payload']['packageId']='Unknown';
        $signed($foreign);check($calls===$before,'unlisted package not dispatched');
        $expired=$widget;$expired['request']['timestamp']=gmdate('Y-m-d\TH:i:s\Z',time()-151);
        $signed($expired);check($calls===$before,'expired widget not dispatched');
        $gateway->properties['WidgetEventIntentID']=43;
        $signed($widget);check($calls===$before,'other webhook widget handler rejected');
        $gateway->properties['WidgetEventIntentID']=0;
        $signed($widget);check($calls===$before,'disabled widget is not dispatched');
        $widgetDiag=json_decode($gateway->GetGatewayDiagnostics(),true);
        check($widgetDiag['widgetEventIntent']===0&&in_array('widget_disabled',array_column($widgetDiag['events'],'result'),true),'safe widget diagnostics expose disabled route');
        check(!str_contains($gateway->GetGatewayDiagnostics(),$base['context']['System']['device']['deviceId']),'no raw device ID in widget diagnosis');

        rejects(function() use($v,$body,$sig,$pem,$capem,$dir){
            $v::VerifyCertificateAndSignature($body.' ',$sig,$pem.$capem,$dir.'/ca.pem');
        },'modified body rejected');
        rejects(function() use($v,$body,$sig,$pem,$capem){
            $v::VerifyCertificateAndSignature($body,$sig,$pem.$capem);
        },'downloaded root not implicitly trusted');
        $wrong=openssl_csr_sign($csr,$ca,$caKey,1,$opts+['x509_extensions'=>'wrong_ext']);
        openssl_x509_export($wrong,$wrongpem);
        rejects(function() use($v,$body,$sig,$wrongpem,$dir){
            $v::VerifyCertificateAndSignature($body,$sig,$wrongpem,$dir.'/ca.pem');
        },'wrong SAN rejected');
    } finally {
        foreach(glob($dir.'/*') as $f) unlink($f);
        rmdir($dir);
    }
    echo "Audio callback regression tests passed\n";
}
