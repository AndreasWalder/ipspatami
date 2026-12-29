<?php
/** SPDX-License-Identifier: GPL-2.0-or-later
 * Offline tests for legacy IPSModule visibility and behavior.
 */
namespace Patami\IPS\System {
    class IPS {
        public static $names=[];
        public static function SetName($id,$name){self::$names[$id]=$name;}
    }
}
namespace {
    // Official SymconStubs IPSModule exposes these methods as protected, with untyped legacy arguments.
    class IPSModule {
        public $registered=[];
        public $sent=[];
        public $debugRecords=[];
        protected function SendDebug($tag,$message,$format){$this->debugRecords[]=[$tag,$message,$format];}
        protected function RegisterVariableBoolean($ident,$name,$profile='',$position=0){return $this->register('bool',$ident,$name,$profile,$position);}
        protected function RegisterVariableFloat($ident,$name,$profile='',$position=0){return $this->register('float',$ident,$name,$profile,$position);}
        protected function RegisterVariableInteger($ident,$name,$profile='',$position=0){return $this->register('int',$ident,$name,$profile,$position);}
        protected function RegisterVariableString($ident,$name,$profile='',$position=0){return $this->register('string',$ident,$name,$profile,$position);}
        private function register($type,$ident,$name,$profile,$position){
            $id=count($this->registered)+100;$this->registered[$id]=[$type,$ident,$name,$profile,$position];return $id;
        }
        protected function SendDataToParent($data){$this->sent[]=['parent',json_decode($data,true)];return 'ok';}
        protected function SendDataToChildren($data){$this->sent[]=['children',json_decode($data,true)];}
    }
    spl_autoload_register(function($class){
        $p=__DIR__.'/../libs/'.str_replace('\\','/',$class).'.php';
        if(is_file($p))require $p;
    });
    class CompatModule extends \Patami\IPS\Modules\Module {
        public function __construct(){}
        public function linkForTest($url){return self::linkAction($url);}
        public function exerciseDebug(){return $this->DebugValue(123,['a'=>true]);}
        public function exercise(){
            return [
                $this->RegisterVariableBooleanEx('B','Bool','~Switch',1),
                $this->RegisterVariableFloatEx('F','Float','~Temperature',2),
                $this->RegisterVariableIntegerEx('I','Integer',['PRESENTATION'=>'demo'],3),
                $this->RegisterVariableStringEx('S','String','',4),
                $this->SendEncodedDataToParent('test',['v'=>1]),
                $this->SendEncodedDataToChildren('test',['v'=>2])
            ];
        }
    }
    function check($ok,$label){if(!$ok)throw new \RuntimeException('FAIL: '.$label);}
    $m=new CompatModule();
    foreach(['Boolean','Float','Integer','String'] as $type){
        foreach(['','Ex'] as $suffix){
            $name='RegisterVariable'.$type.$suffix;
            check((new \ReflectionMethod($m,$name))->isProtected(),$name.' is internal, not reflected into Symcon function registry');
        }
    }
    foreach(['SendEncodedDataToParent','SendEncodedDataToChildren'] as $name){
        check((new \ReflectionMethod($m,$name))->isProtected(),$name.' accepts arrays internally');
    }
    check($m->exercise()===[100,101,102,103,'ok',null],'all internal helpers preserve return values');
    check($m->registered[102]===['int','I','Integer',['PRESENTATION'=>'demo'],3],'new presentations remain supported without narrowing inherited signature');
    check(\Patami\IPS\System\IPS::$names===[100=>'Bool',101=>'Float',102=>'Integer',103=>'String'],'Ex helpers still rename variables');
    check($m->sent===[['parent',['v'=>1,'DataID'=>'test']],['children',['v'=>2,'DataID'=>'test']]],'internal data flow unchanged');
    // Both invalid Object Group rule types must continue the surrounding foreach.
    $group=file_get_contents(__DIR__.'/../Object Group/module.php');
    check(str_contains($group,'// Unknown reference value: skip the entire rule, not just the switch.'."\n".'                    continue 2;'),'invalid reference skips rule');
    check(str_contains($group,'// Unknown comparator: skip the entire rule, not just the switch.'."\n".'                    continue 2;'),'invalid comparator skips rule');
    $rgb=file_get_contents(__DIR__.'/../Split RGB/module.php');
    check(str_contains($rgb,'public function SetSwitch(bool $status)'),'RGB switch public argument is bool');
    check(str_contains($rgb,'public function SetColor(int $color)'),'RGB color public argument is int');
    check($m->exerciseDebug()===$m&&$m->debugRecords===[['123',serialize(['a'=>true]),0]],'mixed debug value preserved through typed public API');
    foreach(['Debug','DebugEx'] as $name){
        $r=new \ReflectionMethod($m,$name);
        check((string)$r->getParameters()[0]->getType()==='string'&&(string)$r->getParameters()[1]->getType()==='string',$name.' scalar export');
    }
    $intent=file_get_contents(__DIR__.'/../Alexa Custom Skill Intent/module.php');
    check(str_contains($intent,'public function Execute(string $ticket)'),'intent execution public argument is string');
    // Scan ALL shipped concrete modules and inherited module source classes for omitted parameter types.
    $files=['Alexa Custom Skill Intent/module.php','Alexa Custom Skill WebHook/module.php','Alexa System Info Demo Skill/module.php','Auto Switch/module.php','Framework/module.php','Object Group/module.php','Scene Switcher/module.php','Split RGB/module.php','libs/Patami/IPS/IO/IOModule.php','libs/Patami/IPS/IO/WebHookIOModule.php','libs/Patami/IPS/IO/WebOAuthIOModule.php','libs/Patami/IPS/Modules/Module.php','libs/Patami/IPS/Modules/SingletonModule.php','libs/Patami/IPS/Services/Alexa/Skills/Custom/IOModuleTrait.php','libs/Patami/IPS/Services/Alexa/Skills/Custom/WebHookIOModule.php','libs/Patami/IPS/Services/Alexa/Skills/Custom/WebOAuthIOModule.php'];
    $kernelHooks=['__construct','RequestAction','MessageSink','ReceiveData','ForwardData'];
    foreach($files as $file){
        $source=file_get_contents(__DIR__.'/../'.$file);
        preg_match_all('/\bpublic\s+function\s+(\w+)\s*\(([^)]*)\)/',$source,$methods,PREG_SET_ORDER);
        foreach($methods as $method){
            if(in_array($method[1],$kernelHooks,true))continue;
            foreach(explode(',',$method[2]) as $parameter){
                if(trim($parameter)==='')continue;
                check(!preg_match('/^\s*\$/',$parameter),$file.'::'.$method[1].' untyped public parameter '.$parameter);
            }
        }
    }
    $link="https://example.test/what's-new?q=1";
    $action=(new CompatModule())->linkForTest($link);
    check(substr($action,-1)===';' && $action==='echo '.var_export($link,true).';','complete escaped form action');
    ob_start();eval($action);$out=ob_get_clean();
    check($out===$link,'form action returns exact URL');
    echo "PASS: internal helpers, mixed debug, Object Group guards, all eight module public signatures\n";
}
