<?php
/** SPDX-License-Identifier: GPL-2.0-or-later
 * Offline regression checks: actual SDK request/response/instance-intent classes;
 * the Symcon runtime and its global instance calls are stubbed.
 */
namespace Patami\IPS\IO {
    class IOModule {}
}
namespace Patami\IPS\I18N {
    class Translator { public static function Get($key) { return $key; } }
}
namespace Patami\IPS\System {
    class IPS {
        public static function GetInstance($id) {
            return ['ModuleInfo'=>['ModuleID'=>'{F14921A2-405D-4576-A389-95FB9A5CD730}']];
        }
        public static function GetInstanceListByModuleId($id) { return [42]; }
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
        public function ReadIntentProperty(SDK\ModuleIntent $intent, $name) { return null; }
        public function Debug($tag, $message, array $data = null) {}
    }
    function ACSIntent_GetParentId($id) { return $id === 42 ? 7 : 99; }
    function ACSIntent_GetIntentName($id) { return 'GetHaus'; }
    $calls = 0;
    $returnDirective = false;
    $directive = ['type'=>'AudioPlayer.Play','playBehavior'=>'ENQUEUE',
        'audioItem'=>['stream'=>['url'=>'https://example.invalid/audio','token'=>'dummy',
           'expectedPreviousToken'=>'previous','offsetInMilliseconds'=>0]]];
    function ACSIntent_Execute($id, $request) {
        global $calls, $returnDirective, $directive;
        $calls++;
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
    function check($condition,$name) {
        if (!$condition) throw new \RuntimeException('FAIL: '.$name);
    }
    function rejects(callable $fn,$name) {
        $caught=false;
        try {$fn();} catch (\Throwable $e) {$caught=true;}
        check($caught,$name);
    }
    $io=new FakeIO();
    $base=['version'=>'1.0','context'=>['System'=>[
        'application'=>['applicationId'=>'test-app'],'user'=>['userId'=>'test-user'],
        'device'=>['deviceId'=>'amzn1.ask.device.'.str_repeat('A',156)]]],
        'request'=>['type'=>'AudioPlayer.PlaybackStarted',
            'requestId'=>'amzn1.echo-api.request.aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'locale'=>'de-DE','timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),'token'=>'test-token']];
    $process=function($data) use ($io) {return (new SDK\WebHookRequest($io,$data,'de-DE'))->Process();};
    foreach (SDK\WebHookRequest::AUDIO_EVENT_TYPES as $type) {
        $event=$base; $event['request']['type']=$type;
        $r=$process($event);
        check($r->GetText()==='{"version":"1.0","response":{}}',$type.' null response accepted');
    }
    check($calls===9,'all 9 events dispatched once');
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
