<?php
/**
 * Patami IPS Framework
 *
 * @package IPSPATAMI
 * @version 3.4
 * @link https://bitbucket.org/patami/ipspatami
 *
 * @author Florian Wiethoff <florian.wiethoff@patami.com>
 * @copyright 2017 Florian Wiethoff
 * Changes 2026-12-27: Andreas Walder — sessionless Alexa audio callbacks; optional gateway diagnostics and verification.
 *
 * @license GPL
 * This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later
 * version.
 * This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
 * warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * By intentionally submitting any modifications, corrections or derivatives to this work, or any other work intended
 * for use with this Software, to the author, you confirm that you are the copyright holder for those contributions and
 * you grant the author a nonexclusive, worldwide, irrevocable, royalty-free, perpetual, license to use, copy, create
 * derivative works based on those contributions, and sublicense and distribute those contributions and any derivatives
 * thereof.
 */


namespace Patami\IPS\Services\Alexa\Skills\Custom;


use Patami\IPS\I18N\Translator;
use Patami\IPS\IO\WebHookIOModule as BaseWebHookIOModule;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\InvalidIntentConfigurationPropertyException;
use Patami\IPS\Services\Alexa\Skills\LocaleInterface;
use Patami\IPS\System\IPS;


/**
 * Abstract base class used to implement IPS WebHook modules that communicate with Amazon servers for uncertified Alexa Custom Skills.
 *
 * If you want to implement an IPS module for a certified skill, use the WebOAuthModule base class instead.
 *
 * @see WebOAuthIOModule
 *
 * @package IPSPATAMI
 */
abstract class WebHookIOModule extends BaseWebHookIOModule implements IOInterface, IntentContainerInterface, LocaleInterface
{

    // Include the common code for Custom skills
    use IOModuleTrait {
        ProcessRequest as private ProcessStandardRequest;
    }

    /** IPS status code used to indicate that the format of the Application ID is invalid. */
    const STATUS_ERROR_APPLICATION_ID_INVALID = 301;

    /** IPS status code used to indicate that the format of the User ID is invalid. */
    const STATUS_ERROR_USER_ID_INVALID = 302;

    /** IPS status code used to indicate that the configured LaunchIntent intent instance is incorrect (wrong module GUID). */
    const STATUS_ERROR_LAUNCH_REQUEST_INTENT_INVALID = 303;

    /** IPS status code used to indicate that the configured LaunchIntent intent instance is bound to another WebHook instance. */
    const STATUS_ERROR_LAUNCH_REQUEST_INTENT_WRONG_CONNECTION = 304;

    /**
     * Registers configuration properties for the instance and its built-in intent classes.
     * @throws InvalidIntentConfigurationPropertyException if the type of an intent configuration property is invalid.
     * @see IOModuleTrait::CustomSkillCreate()
     */
    public function Create()
    {
        // Register the configuration properties requested by the built-in intent classes and the base WebHookIOModule class
        $this->CustomSkillCreate();

        /** @noinspection PhpUndefinedMethodInspection */
        $this->RegisterPropertyString('ApplicationID', '');
        /** @noinspection PhpUndefinedMethodInspection */
        $this->RegisterPropertyString('UserID', '');
        /** @noinspection PhpUndefinedMethodInspection */
        $this->RegisterPropertyInteger('LaunchIntentID', 0);
        $this->RegisterPropertyInteger('AudioEventIntentID', 0);
        $this->RegisterPropertyString('AudioEventCAFile', '');
        $this->RegisterPropertyInteger('GatewaySignatureMode', 0);
        $this->RegisterPropertyBoolean('ProtectGatewayDebug', true);
        $this->RegisterPropertyBoolean('AudioVoiceFallback', false);
        $this->RegisterPropertyInteger('APLEventIntentID', 0);
        $this->RegisterPropertyInteger('WidgetEventIntentID', 0);
    }

    /**
     * Returns the IPS module configuration form data.
     * {@inheritDoc}
     * The Alexa WebHookIOModule implementation adds status codes, translations and configuration form fields to configure
     * the Application ID, the user ID and the LaunchRequest intent instance.
     * @see IOModuleTrait::GetCustomSkillConfigurationFormData()
     */
    protected function GetConfigurationFormData()
    {
        // Get the configuration form specified by the build-in intent classes and the base WebHookIOModule class
        $data = $this->GetCustomSkillConfigurationFormData();

        $data['elements'][] = array('type' => 'ExpansionPanel',
            'caption' => 'Alexa AudioPlayer / PlaybackController', 'items' => array(
                array('type' => 'Label', 'label' => 'Optional: Audio-Ereignisse an einen Intent dieses WebHooks weiterleiten. Skill-ID, Benutzer-ID und Amazon-Signatur werden geprüft.'),
                array('type' => 'SelectInstance', 'name' => 'AudioEventIntentID', 'caption' => 'Audio-Ereignis-Intent (0 = deaktiviert)'),
                array('type' => 'ValidationTextBox', 'name' => 'AudioEventCAFile', 'caption' => 'CA-Zertifikatdatei auf dem Symcon-Server (optional)')
            ));

        $data['elements'][] = array('type'=>'ExpansionPanel','caption'=>'Alexa – optionale Erweiterungen',
            'items'=>array(
                array('type'=>'CheckBox','name'=>'AudioVoiceFallback','caption'=>'Fehlende Audio-Sprach-Intents an Audio-Ereignis-Intent weiterleiten'),
                array('type'=>'SelectInstance','name'=>'APLEventIntentID','caption'=>'APL-UserEvent-Intent (0 = bestehende APL-Routen)'),
                array('type'=>'SelectInstance','name'=>'WidgetEventIntentID','caption'=>'Haus-Widget-Ereignis-Intent (GetHaus mit Action-Skript; 0 = deaktiviert)'),
                array('type'=>'Label','label'=>'Widgets: Nur signierte Requests der eingetragenen Skill-/Benutzer-ID an den ausgewählten Script-Intent. Keine erfundene Session-ID.'),
                array('type'=>'Select','name'=>'GatewaySignatureMode','caption'=>'Signaturprüfung normaler Anfragen',
                    'options'=>array(
                        array('label'=>'Kompatibel (bisherige Prüfung)','value'=>0),
                        array('label'=>'Beobachten (prüfen, nicht blockieren)','value'=>1),
                        array('label'=>'Erzwingen (nur gültig signierte Anfragen)','value'=>2))),
                array('type'=>'CheckBox','name'=>'ProtectGatewayDebug','caption'=>'Sensible Gateway-Debugdetails ausblenden'),
                array('type'=>'Label','label'=>'Neue Weiterleitungen sind optional. Audio-Ereignisse bleiben immer signaturgeprüft. Vor dem Erzwingen zunächst Beobachten testen.')
            ));
        $diagnosticJson=$this->GetGatewayDiagnostics();
        $diagnosticData=json_decode($diagnosticJson,true);
        $data['actions'][]=array('type'=>'ExpansionPanel','caption'=>'Alexa – Diagnose / Intent-Zuordnung',
            'items'=>array(
                array('type'=>'Button','caption'=>'Diagnose aktualisieren','onClick'=>'ACSWebHook_RefreshGatewayDiagnostics($id);'),
                array('type'=>'Button','caption'=>'Objektübergabe passiv prüfen','onClick'=>'ACSWebHook_TestIntentBridge($id);'),
                array('type'=>'List','name'=>'GatewayIntentRows','caption'=>'Intent-Zuordnung (nur lesend)',
                    'rowCount'=>12,'add'=>false,'delete'=>false,'loadValuesFromConfiguration'=>false,
                    'columns'=>array(
                        array('name'=>'intent','caption'=>'Intent','width'=>'230px','save'=>false),
                        array('name'=>'id','caption'=>'Instanz','width'=>'85px','save'=>false),
                        array('name'=>'action','caption'=>'Action-Skript','width'=>'115px','save'=>false),
                        array('name'=>'status','caption'=>'Status','width'=>'150px','save'=>false)),
                    'values'=>$diagnosticData['intents']??array()),
                array('type'=>'ValidationTextBox','name'=>'GatewayDiagnosticJson','caption'=>'Diagnose-JSON (letzte 60 Anfragen, ohne Zugangsdaten)',
                    'value'=>$diagnosticJson,'multiline'=>true,'width'=>'100%')
            ));

        // Add the configuration field to select the LaunchRequest intent instance if it should be displayed
        if ($this->IsLaunchIntentIdPropertyVisible()) {
            array_unshift($data['elements'],
                array(
                    'type' => 'Label',
                    'label' => Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.launch_intent.label')
                ),
                array(
                    'type' => 'SelectInstance',
                    'name' => 'LaunchIntentID',
                    'caption' => ''
                )
            );
        }

        // Add the configuration fields to specify the Application ID and the user ID
        array_unshift($data['elements'],
            array(
                'type' => 'Label',
                'label' => Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.application_id.label')
            ),
            array(
                'type' => 'ValidationTextBox',
                'name' => 'ApplicationID',
                'caption' => ''
            ),
            array(
                'type' => 'Label',
                'label' => Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.user_id.label')
            ),
            array(
                'type' => 'ValidationTextBox',
                'name' => 'UserID',
                'caption' => ''
            )
        );

        // Add the status codes used to indicate errors
        array_unshift($data['status'],
            array(
                'code' => self::STATUS_ERROR_APPLICATION_ID_INVALID,
                'icon' => 'error',
                'caption' => Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.status.application_id_invalid')
            ),
            array(
                'code' => self::STATUS_ERROR_USER_ID_INVALID,
                'icon' => 'error',
                'caption' => Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.status.user_id_invalid')
            ),
            array(
                'code' => self::STATUS_ERROR_LAUNCH_REQUEST_INTENT_INVALID,
                'icon' => 'error',
                'caption' => Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.status.launch_request_intent_invalid')
            ),
            array(
                'code' => self::STATUS_ERROR_LAUNCH_REQUEST_INTENT_WRONG_CONNECTION,
                'icon' => 'error',
                'caption' => Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.status.launch_request_intent_wrong_connection')
            )
        );

        // Return the configuration form
        return $data;
    }

    /**
     * Checks if the LaunchIntent select field should be displayed on the configuration form.
     * Concrete child classes can override this method to hide the form field. In that case, the launch intent class
     * name should be specified using WebOAuthIOModule::GetLaunchIntentClassName(). If you don't do that, Alexa will
     * read an error message if a LaunchIntent request comes in.
     * @return bool True if the LaunchIntent select field should be displayed on the configuration form.
     * @see WebOAuthIOModule::GetLaunchIntentClassName()
     */
    protected function IsLaunchIntentIdPropertyVisible()
    {
        return true;
    }

    /**
     * Returns the translated label of the WebHook URL sub path field.
     * @return string|null Translated label of the WebHook URL sub path field.
     */
    protected function GetWebHookLabel()
    {
        return Translator::Get('patami.framework.services.alexa.custom.webhookiomodule.form.webhook_path.label');
    }

    /**
     * Returns the default WebHook sub path to be used when none has been configured yet.
     * It is recommended that you override this method in your concrete child class to make sure every module uses
     * an unique default sub path to avoid conflicts.
     * @return string Default WebHook sub path.
     */
    protected function GetDefaultWebHookSubPath()
    {
        return 'alexa/custom';
    }

    /**
     * Validates the Application ID, the User ID and the LaunchRequest intent instance and calls the parent method.
     * The parent method is used to validate and register the WebHook.
     */
    protected function Configure()
    {
        // Validate Application ID
        $id = $this->GetAllowedApplicationId();
        if (! preg_match('/^amzn1\.ask\.skill\.[0-9a-f]{8}\-[0-9a-f]{4}\-[0-9a-f]{4}\-[0-9a-f]{4}\-[0-9a-f]{12}$/', $id)) {
            $this->DebugValue('Application ID Validation', 'ID is invalid');
            /** @noinspection PhpUndefinedMethodInspection */
            $this->SetStatus(self::STATUS_ERROR_APPLICATION_ID_INVALID);
            return;
        }
        $this->DebugValue('Application ID Validation', 'ID is valid');

        // Validate User ID
        $id = (string)$this->GetAllowedUserId();
        if ($id !== '') {
            if (!preg_match('/^amzn1\.ask\.account\.[0-9A-Z]+$/', $id)) {
                $this->DebugValue('User ID Validation', 'ID is invalid');
                /** @noinspection PhpUndefinedMethodInspection */
                $this->SetStatus(self::STATUS_ERROR_USER_ID_INVALID);
                return;
            }
            $this->DebugValue('User ID Validation', 'ID is valid');
        } else {
            // empty = allow all users (no whitelist)
            $this->DebugValue('User ID Validation', 'ID is empty (allow all users)');
        }

        // Validate Launch Request Intent ID
        $id = $this->GetLaunchIntentId();
        if ($id == 0) {
            // No intent is set, this is OK, but will generate a voice warning if the skill is called without a command
            $this->DebugValue('Launch Request Intent ID Validation', 'No intent set');
        } else {
            $info = IPS::GetInstance($id);
            // Validate module is of the correct type
            $moduleId = $info['ModuleInfo']['ModuleID'];
            if ($moduleId != '{F14921A2-405D-4576-A389-95FB9A5CD730}') {
                $this->DebugValue('Launch Request Intent ID Validation', sprintf('Wrong instance type (%s)', $moduleId));
                /** @noinspection PhpUndefinedMethodInspection */
                $this->SetStatus(self::STATUS_ERROR_LAUNCH_REQUEST_INTENT_INVALID);
                return;
            }
            // Validate the module is connected to ourselves
            $parentId = $info['ConnectionID'];
            /** @noinspection PhpUndefinedFieldInspection */
            if ($parentId !== $this->InstanceID) {
                $this->DebugValue('Launch Request Intent ID Validation', 'Intent instance is not connected to this WebHook');
                /** @noinspection PhpUndefinedMethodInspection */
                $this->SetStatus(self::STATUS_ERROR_LAUNCH_REQUEST_INTENT_WRONG_CONNECTION);
                return;
            }
            $this->DebugValue('Launch Request Intent ID Validation', 'ID is valid');
        }

        parent::Configure();
    }

    public function GetAudioEventIntentId()
    {
        return (int)$this->ReadPropertyInteger('AudioEventIntentID');
    }

    /** Per-request data only. It is reset in finally, never used as persistent authentication. */
    private $gatewayTrace = null;
    private $gatewaySignatureVerified = false;

    public function GetAPLEventIntentId()
    {
        return (int)$this->ReadPropertyInteger('APLEventIntentID');
    }

    public function GetWidgetEventIntentId()
    {
        return (int)$this->ReadPropertyInteger('WidgetEventIntentID');
    }

    /** Advertise six blind actions; the gateway still requires trusted widget provenance. */
    public function GetWidgetActionContractVersion(): int
    {
        return 2;
    }

    public function IsGatewaySignatureVerified()
    {
        return $this->gatewaySignatureVerified === true;
    }

    public function MayUseAudioVoiceFallback(array $data, string $intentName)
    {
        return $this->ReadPropertyBoolean('AudioVoiceFallback') && $this->GetAudioEventIntentId()>0
            && $this->IsGatewaySignatureVerified() && GatewayDiagnostics::IsVoiceCandidate($data)
            && $intentName===($data['request']['intent']['name']??null);
    }

    /** Do not let new diagnostic storage, logging or formatting interrupt the working Skill. */
    public function RecordGatewayRoute(string $kind, string $name, int $id=0)
    {
        if (!is_array($this->gatewayTrace)) return;
        $name=GatewayDiagnostics::Name($name);
        if (!in_array($kind,array('InstanceIntent','ModuleIntent','audio_fallback','apl_explicit','audio_event','widget_event'),true))
            $kind='handler';
        if (count($this->gatewayTrace['routes'])<8) {
            $entry=array('kind'=>$kind,'name'=>$name,'id'=>(int)$id);
            $this->gatewayTrace['routes'][]=$entry;
        }
    }

    protected function RecordGatewayError(\Throwable $error)
    {
        if (is_array($this->gatewayTrace)) {
            $this->gatewayTrace['error']=is_object($error)?get_class($error):'handler_error';
            if ($error instanceof \Throwable && in_array($error->getMessage(),array(
                'widget_request_not_verified','widget_envelope_invalid','widget_arguments_invalid',
                'widget_music_requires_session','widget_package_not_allowed','widget_intent_not_ready','widget_response_invalid',
                 'intent_bridge_invalid','intent_bridge_unclaimed','intent_bridge_target_invalid'),true))
                $this->gatewayTrace['reason']=$error->getMessage();
        }
    }

    /** Fail closed outside the actual HTTP request; Debug also runs during module loading. */
    private $protectGatewayDebug = true;
 
    protected function ProcessData()
    {
        // The instance interface is available on live WebHook dispatch only.
        // Never read a property from Debug itself: the kernel also uses it during reflection/reloads.
        $this->protectGatewayDebug=true;
        try {
            try {
                // Use the ordinary configuration API, not IPSModule's instance-interface getter.
                // During module reload a valid configuration may not yet be accessible. Default to protection.
                $id=(int)$this->InstanceID;
                if ($id>0 && function_exists('IPS_InstanceExists') && function_exists('IPS_GetConfiguration')
                    && IPS_InstanceExists($id)) {
                    $cfg=json_decode(IPS_GetConfiguration($id),true);
                    if (is_array($cfg) && ($cfg['ProtectGatewayDebug']??null)===false)
                        $this->protectGatewayDebug=false;
                }
            } catch (\Throwable $ignored) {
                $this->protectGatewayDebug=true;
            }
            return parent::ProcessData();
        } finally {
            $this->protectGatewayDebug=true;
        }
    }

    /** The raw debug switch only affects live requests on this WebHook, never module loading. */
    public function Debug(string $tag, string $message, array $data = null)
    {
        if ($this->protectGatewayDebug) {
            try { $message=GatewayDiagnostics::SafeDebug($tag,$message); }
            catch (\Throwable $ignored) { $message='[Details geschützt]'; }
            $data=null;
        }
        return parent::Debug($tag,$message,$data);
    }

    private function GatewayHistory()
    {
        try {
            $history=json_decode((string)$this->GetBuffer('GatewayEvents'),true);
            return is_array($history)?$history:array();
        } catch (\Throwable $ignored) { return array(); }
    }

    private function StoreGatewayTrace(array $event)
    {
        $lock='Patami.gateway.'.(int)$this->InstanceID;
        $locked=false;
        try {
            $locked=IPS::SemaphoreEnter($lock,50);
            if ($locked) {
                $events=GatewayDiagnostics::Append($this->GatewayHistory(),$event);
                $encoded=json_encode($events);
                if (is_string($encoded)) $this->SetBuffer('GatewayEvents',$encoded);
            }
        } catch (\Throwable $ignored) {
            // Diagnostics may be dropped; never delay or re-execute a live command.
        } finally {
            if ($locked) {
                try { IPS::SemaphoreLeave($lock); } catch (\Throwable $ignored) {}
            }
        }
    }

    public function GetGatewayIntentInventory()
    {
        $rows=array();
        $seen=array();
        try {
            foreach (IPS::GetInstanceListByModuleId(InstanceIntent::INTENT_MODULE_ID) as $id) {
                if ((int)ACSIntent_GetParentId($id)!==(int)$this->InstanceID) continue;
                $instance=IPS::GetInstance($id);
                $name=GatewayDiagnostics::Name(ACSIntent_GetIntentName($id));
                if ($name==='') continue;
                $mode=(int)IPS::GetProperty($id,'IntentType');
                $script=$mode===1?(int)IPS::GetProperty($id,
                    'Patami_IPS_Services_Alexa_Skills_Custom_Intents_Custom_ScriptIntent_ScriptID'):0;
                $active=(int)($instance['InstanceStatus']??0)===102;
                $rows[]=array('intent'=>$name,'id'=>(int)$id,'action'=>$script,
                    'status'=>$active?'active':'inactive');
                $seen[$name]=($seen[$name]??0)+1;
            }
            foreach ($this->GetIntentClassNames() as $class) {
                $intent=$class::Create($this);
                $name=GatewayDiagnostics::Name($intent->GetName());
                if ($name!=='' && !isset($seen[$name])) {
                    $rows[]=array('intent'=>$name,'id'=>0,'action'=>0,
                        'status'=>$intent->IsEnabled()?'built_in':'built_in_disabled');
                    $seen[$name]=1;
                }
            }
        } catch (\Throwable $ignored) {
            $rows[]=array('intent'=>'','id'=>0,'action'=>0,'status'=>'inventory_incomplete');
        }
        foreach ($rows as &$row) {
            if (($seen[$row['intent']]??0)>1) $row['status']='duplicate';
        }
        unset($row);
        foreach (GatewayDiagnostics::STANDARD_AUDIO_INTENTS as $name) {
            if (!isset($seen[$name])) $rows[]=array('intent'=>$name,'id'=>0,'action'=>0,'status'=>'missing');
        }
        return $rows;
    }

    /** Public JSON export contains no raw HTTP body, token, spoken text or Amazon identifiers. */
    public function GetGatewayDiagnostics()
    {
        return json_encode(array(
            'version'=>'3.7',
            'build'=>7,'widgetActionContractVersion'=>$this->GetWidgetActionContractVersion(),
            'intentBridgeProbe'=>json_decode((string)$this->GetBuffer('IntentBridgeProbe'),true)?:array('result'=>'not_tested'),
            'webhook'=>(int)$this->InstanceID,
            'signatureMode'=>(int)$this->ReadPropertyInteger('GatewaySignatureMode'),
            'protectDebug'=>$this->ReadPropertyBoolean('ProtectGatewayDebug'),
            'skillIdConfigured'=>$this->GetAllowedApplicationId()!=='',
            'userIdConfigured'=>$this->GetAllowedUserId()!=='',
            'audioEventIntent'=>$this->GetAudioEventIntentId(),
            'audioVoiceFallback'=>$this->ReadPropertyBoolean('AudioVoiceFallback'),
            'aplEventIntent'=>$this->GetAPLEventIntentId(),
            'widgetEventIntent'=>$this->GetWidgetEventIntentId(),
            'launchIntent'=>$this->GetLaunchIntentId(),
            'intents'=>$this->GetGatewayIntentInventory(),
            'events'=>$this->GatewayHistory()
        ),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
    }

    public function RefreshGatewayDiagnostics()
    {
        $json=$this->GetGatewayDiagnostics();
        $data=json_decode($json,true);
        $this->UpdateFormField('GatewayDiagnosticJson','value',$json);
        $this->UpdateFormField('GatewayIntentRows','values',json_encode($data['intents']??array()));
        return $json;
    }

    /** Probe only the configured local intent; never invoke Execute or an action script. */
    public function TestIntentBridge(): string
    {
        $id=$this->GetWidgetEventIntentId()?:($this->GetAudioEventIntentId()?:($this->GetAPLEventIntentId()?:$this->GetLaunchIntentId()));
        $result='no_valid_intent';
        $ticket=null;
        try {
            if ($id>0) {
                $instance=IPS::GetInstance($id);
                if (($instance['ModuleInfo']['ModuleID']??'')===InstanceIntent::INTENT_MODULE_ID
                    && (int)($instance['InstanceStatus']??0)===102
                    && (int)ACSIntent_GetParentId($id)===(int)$this->InstanceID) {
                    if (!function_exists('ACSIntent_TestLocalBridge')) $result='probe_function_missing';
                    else {
                        $ticket=IntentBridgeProbe::Begin($id);
                        $result=ACSIntent_TestLocalBridge($id,$ticket)===true?'shared_runtime':'not_shared';
                    }
                }
            }
        } catch (\Throwable $ignored) {
            $result='probe_error';
        } finally {
            if (is_string($ticket)) IntentBridgeProbe::Close($ticket);
        }
        $json=json_encode(array('at'=>gmdate('c'),'intent'=>(int)$id,'result'=>$result,'deviceActions'=>0));
        $this->SetBuffer('IntentBridgeProbe',$json);
        $this->RefreshGatewayDiagnostics();
        return $json;
    }

    /** Verify and remember only the public signing certificate, never the received signature/body. */
    private function VerifyGatewayRequest($text,array $data,$requireContext)
    {
        if (!GatewayDiagnostics::MatchesIdentity($data,$this->GetAllowedApplicationId(),$this->GetAllowedUserId(),$requireContext))
            throw new \RuntimeException('identity_mismatch');
        $cache=array();
        try {
            $stored=json_decode((string)$this->GetBuffer('AlexaSigningCertificate'),true);
            if (is_array($stored)) $cache=$stored;
        } catch (\Throwable $ignored) {}
        $next=AudioRequestVerifier::Verify($text,$data,$_SERVER,$this->ReadPropertyString('AudioEventCAFile'),$cache);
        $this->gatewaySignatureVerified=true;
        if ($next!==$cache) {
            try { $this->SetBuffer('AlexaSigningCertificate',json_encode($next)); } catch (\Throwable $ignored) {}
        }
    }

    /** Route new functionality only when explicitly selected; the legacy trait remains the default. */
    protected function ProcessRequest($text)
    {
        $started=microtime(true);
        $data=json_decode($text,true);
        $data=is_array($data)?$data:array();
        $type=$data['request']['type']??null;
        $audio=WebHookRequest::IsAudioEventType($type);
        $widget=WebHookRequest::IsWidgetEnvelope($data);
        $apl=$type===Request::TYPE_APL_USER_EVENT && $this->GetAPLEventIntentId()>0;
        $backgroundError=$type===Request::TYPE_SYSTEM_EXCEPTION_ENCOUNTERED && !isset($data['session']['sessionId']);
        $fallback=$this->ReadPropertyBoolean('AudioVoiceFallback') && $this->GetAudioEventIntentId()>0
            && GatewayDiagnostics::IsVoiceCandidate($data);
        $mode=(int)$this->ReadPropertyInteger('GatewaySignatureMode');
        $strict=$audio||$widget||$apl||$backgroundError||$mode===2;
        $response=null;
        $this->gatewaySignatureVerified=false;
        $this->gatewayTrace=GatewayDiagnostics::RequestInfo($data)+array(
            'at'=>gmdate('c'),'signature'=>'not_checked','routes'=>array(),'result'=>'pending','error'=>'');
        try {
            if ($audio && !$this->GetAudioEventIntentId()) {
                $this->gatewayTrace['result']='audio_disabled';
                return $response=Response::Create()->AsAudioEventResponse();
            }
            if ($widget && !$this->GetWidgetEventIntentId()) {
                $this->gatewayTrace['result']='widget_disabled';
                return $response=Response::Create()->AsAudioEventResponse();
            }
            if ($strict||$mode===1||$fallback) {
                try {
                    $this->VerifyGatewayRequest($text,$data,$audio||$widget||$backgroundError||$fallback);
                    $this->gatewayTrace['signature']='verified';
                } catch (\Throwable $e) {
                    $this->gatewayTrace['signature']=$e instanceof AudioVerificationException
                        ? $e->getMessage() : 'identity_or_verification_error';
                    if ($strict) {
                        $this->gatewayTrace['result']='signature_rejected';
                        $this->DebugValue('Gateway verification rejected',$this->gatewayTrace['signature']);
                        http_response_code(400);
                        return $response=Response::Create()->AsAudioEventResponse();
                    }
                }
            }

            // Amazon reports device/response errors outside a session. No action script is invoked.
            if ($backgroundError) {
                $this->gatewayTrace['result']='system_notification';
                return $response=Response::Create()->AsAudioEventResponse();
            }

            if (!$audio && !$widget) {
                $response=$this->ProcessStandardRequest($text);
            } else {
                $className=$this->GetRequestClassName();
                $response=$className::CreateFromText($this,$text,$this->GetLocale())->Process();
            }
            $this->gatewayTrace['result']=$this->gatewayTrace['error']!==''?'handler_error':'processed';
            return $response;
        } catch (\Throwable $e) {
            $this->RecordGatewayError($e);
            $this->gatewayTrace['result']='handler_error';
            $this->DebugValue('Gateway dispatch failed',get_class($e));
            if ($audio||$widget||$backgroundError) {
                http_response_code(400);
                return $response=Response::Create()->AsAudioEventResponse();
            }
            // Catch PHP-level errors without retrying an action. Normal Exceptions are
            // still handled by the original trait as before.
            return $response=Response::CreatePlainText('Der Skill konnte die Anfrage nicht verarbeiten.');
        } finally {
            try {
                $this->gatewayTrace['elapsedMs']=(int)round((microtime(true)-$started)*1000);
                if ($response instanceof Response)
                    $this->gatewayTrace['response']=GatewayDiagnostics::ResponseInfo($response->GetData());
                $this->StoreGatewayTrace($this->gatewayTrace);
            } catch (\Throwable $ignored) {}
            $this->gatewayTrace=null;
            $this->gatewaySignatureVerified=false;
        }
    }

    /**
     * Returns the FQCN of the WebHookRequest class.
     * The WebHook I/O requires a specialized Request class which is used to authenticate the user using the user ID.
     * You normally don't need to override this method or the WebHookRequest class.
     * @return string FQCN of the WebHookRequest class.
     * @see WebHookRequest
     */
    protected function GetRequestClassName()
    {
        return 'Patami\\IPS\\Services\\Alexa\\Skills\\Custom\\WebHookRequest';
    }

    /**
     * Returns the configured application ID.
     * @return string Allowed application ID.
     */
    public function GetAllowedApplicationId()
    {
        /** @noinspection PhpUndefinedMethodInspection */
        return @$this->ReadPropertyString('ApplicationID');
    }

    /**
     * Returns the configured user ID.
     * @return string Allowed user ID.
     */
    public function GetAllowedUserId()
    {
        /** @noinspection PhpUndefinedMethodInspection */
        return @$this->ReadPropertyString('UserID');
    }

    /**
     * Returns the IPS object ID of the configured LaunchRequest intent instance.
     * @return int IPS object ID of the LaunchRequest intent instance.
     */
    public function GetLaunchIntentId()
    {
        /** @noinspection PhpUndefinedMethodInspection */
        return @$this->ReadPropertyInteger('LaunchIntentID');
    }

}

