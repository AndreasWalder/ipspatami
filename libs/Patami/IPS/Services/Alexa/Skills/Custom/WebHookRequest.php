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
 * Changes 2026-12-27: Andreas Walder — sessionless Alexa audio callbacks.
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


use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\ApplicationIdNotAllowedException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\InvalidRequestIdException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\InvalidRequestVersionException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\InvalidSessionIdException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\LaunchRequestIntentNotSetException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\LocaleNotSupportedException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\RequestTypeNotSupportedException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\UserIdNotAllowedException;
use Patami\IPS\Services\Alexa\Skills\Custom\Exceptions\IntentNotFoundException;


/**
 * Class for requests from uncertified Amazon Alexa Custom Skills using User ID for authentication.
 *
 * You can use this class as a base class if you want to implement your own Alexa Custom Skills that you will only use
 * in your own IPS installation. If you want to distribute them to others (like we did with the example skills), then
 * users will need to setup the configuration in the Amazon Developer Console themselves. You also cannot certify them.
 * The main advantage is, that you do not need to certify them and that you don't need to ask the Symcon GmbH for a
 * OAuth token.
 *
 * @see WebOAuthRequest
 * @see WebHookIOModule
 *
 * @package IPSPATAMI
 */
class WebHookRequest extends Request
{

    /** Exact allowlist; never accept an arbitrary AudioPlayer.* or PlaybackController.* name. */
    const AUDIO_EVENT_TYPES = array(
        'AudioPlayer.PlaybackStarted',
        'AudioPlayer.PlaybackNearlyFinished',
        'AudioPlayer.PlaybackFinished',
        'AudioPlayer.PlaybackStopped',
        'AudioPlayer.PlaybackFailed',
        'PlaybackController.NextCommandIssued',
        'PlaybackController.PreviousCommandIssued',
        'PlaybackController.PauseCommandIssued',
        'PlaybackController.PlayCommandIssued'
    );

    /** Dedicated allowlist for the IAH widget protocol. No arbitrary APL event or intent is redirected. */
    const WIDGET_LIFECYCLE_TYPES = array(
        'Alexa.DataStore.PackageManager.UsagesInstalled',
        'Alexa.DataStore.PackageManager.UsagesRemoved',
        'Alexa.DataStore.PackageManager.UpdateRequest',
        'Alexa.DataStore.PackageManager.InstallationError',
        'Alexa.DataStore.DataStoreError'
    );
    const WIDGET_PACKAGES = array('IAHJalousien','IAHLicht','IAHHausmusik','IAHAllgemein');

    public static function IsWidgetEnvelope(array $data)
    {
        $request=$data['request']??array();
        if (!is_array($request)) return false;
        $type=$request['type']??null;
        $args=$request['arguments']??null;
        return in_array($type,self::WIDGET_LIFECYCLE_TYPES,true)
            || ($type===self::TYPE_APL_USER_EVENT && is_array($args) && ($args[0]??null)==='iahWidgetV1');
    }

    private $widgetActionScriptId=0;

    /** Trusted server-side provenance, set only while executing the verified configured widget handler. */
    public function GetWidgetActionScriptId()
    {
        return $this->widgetActionScriptId;
    }

    public function Process()
    {
        if (!self::IsWidgetEnvelope($this->data)) return parent::Process();
        if (!method_exists($this->io,'IsGatewaySignatureVerified') || !$this->io->IsGatewaySignatureVerified()
            || !GatewayDiagnostics::MatchesIdentity($this->data,$this->io->GetAllowedApplicationId(),$this->io->GetAllowedUserId(),true))
            throw new \RuntimeException('widget_request_not_verified');
        $id=$this->io->GetWidgetEventIntentId();
        if (!$id) return Response::Create()->AsAudioEventResponse();
        $request=$this->data['request'];
        $type=$request['type'];
        $requestId=$request['requestId']??null;
        $device=$this->data['context']['System']['device']['deviceId']??null;
        if (($this->data['version']??null)!=='1.0'||!is_string($requestId)||$requestId===''||strlen($requestId)>512
            ||preg_match('/[\x00-\x20\x7f]/',$requestId)
            ||!AudioRequestVerifier::FreshTimestamp($request['timestamp']??null,time())
            ||!is_string($device)||!str_starts_with($device,'amzn1.ask.device.')||strlen($device)<=strlen('amzn1.ask.device.')||strlen($device)>2048)
            throw new \UnexpectedValueException('widget_envelope_invalid');
        $this->requestId=$requestId;
        $this->requestType=$type;
        $this->deviceId=$device;
        if (isset($this->data['session']['sessionId'])) parent::ValidateSessionId();
        else $this->sessionId=null;
        $standard=false;
        if ($type===self::TYPE_APL_USER_EVENT) {
            $args=$request['arguments'];
            if (array_values($args)!==$args||!in_array($args[1]??null,array('blinds','lights','music','general'),true))
                throw new \UnexpectedValueException('widget_arguments_invalid');
            $cmd=$args[2]??null;$kind=$args[1];
            if (in_array($cmd,array('pair','refresh'),true)&&count($args)===3) {
                $standard=$cmd==='pair';
            } elseif ($kind==='general'&&(
                (count($args)===3&&in_array($cmd,array('home','webfront','tile'),true))
                ||(count($args)===4&&in_array($cmd,array('webfront','tile'),true)
                    &&in_array($args[3],array('allowed','blocked','failed','manual'),true)
                    &&is_string($request['token']??null)&&preg_match('/^iah-local-[a-f0-9]{32}$/D',$request['token']))
            )) {
                if ($this->sessionId===null) throw new \UnexpectedValueException('widget_navigation_requires_session');
                $standard=true;
            } elseif ($kind==='music'&&count($args)===3&&in_array($cmd,array('open','pause','resume','previous','next','stop'),true)) {
                if ($this->sessionId===null) throw new \UnexpectedValueException('widget_music_requires_session');
                $standard=true;
            } elseif ($kind!=='music'&&$cmd==='rule'&&count($args)===6&&is_string($args[3])
                &&(
                    ($kind==='blinds'&&in_array($args[3],array('OG','EG','ALL'),true)&&in_array($args[4],array(0,1,2,3,4,5),true))
                    ||($kind==='blinds'&&$args[3]==='KG'&&in_array($args[4],array(0,1,2),true))
                    ||($kind==='blinds'&&$args[3]==='MODE'&&in_array($args[4],array(0,1),true))
                    ||($kind==='lights'&&in_array($args[3],array('OG','EG','KG','ALL'),true)&&in_array($args[4],array(0,1),true))
                )
                &&is_string($args[5])&&preg_match('/^[a-f0-9]{64}$/D',$args[5])) {
                // All command and hash checks are repeated by the actual home module.
                $standard=false;
            } else throw new \UnexpectedValueException('widget_arguments_invalid');
        } elseif ($type!=='Alexa.DataStore.DataStoreError') {
            $package=$request['payload']['packageId']??$request['packageId']??null;
            if (!in_array($package,self::WIDGET_PACKAGES,true))
                throw new \UnexpectedValueException('widget_package_not_allowed');
        }
        if ($standard&&$this->sessionId!==null&&is_string($request['locale']??null)&&$request['locale']!=='') $this->ValidateLocale();
        // Verify the exact selected active script intent on this gateway, never a request-supplied ID.
        $intent=InstanceIntent::CreateByInstanceId($this->io,$id);
        $instance=\Patami\IPS\System\IPS::GetInstance($id);
        $mode=(int)\Patami\IPS\System\IPS::GetProperty($id,'IntentType');
        $script=(int)\Patami\IPS\System\IPS::GetProperty($id,'Patami_IPS_Services_Alexa_Skills_Custom_Intents_Custom_ScriptIntent_ScriptID');
        if ((int)($instance['InstanceStatus']??0)!==102||$mode!==1||$script<=0||!\Patami\IPS\System\IPS::ScriptExists($script))
            throw new \UnexpectedValueException('widget_intent_not_ready');
        $this->LoadSessionAttributes();
        $this->LoadAplUserEvent();
        $this->intentStack[]=$intent->GetName();
        $this->io->RecordGatewayRoute('widget_event',$intent->GetName(),$id);
        $this->widgetActionScriptId=$script;
        $this->isProcessing=true;
        try {
            $response=$intent->Execute($this);
            // Lifecycle callbacks and INLINE actions are silent. No session ID is invented.
            if (!$standard||$this->sessionId===null||$response===null)
                return Response::Create()->AsAudioEventResponse();
            if (!$response instanceof Response) throw new \UnexpectedValueException('widget_response_invalid');
            return $response;
        } finally {
            $this->isProcessing=false;
            $this->widgetActionScriptId=0;
        }
    }

    public static function IsAudioEventType($type)
    {
        return in_array($type, self::AUDIO_EVENT_TYPES, true);
    }

    public function IsAudioEvent()
    {
        return self::IsAudioEventType($this->data['request']['type'] ?? null);
    }

    protected function ValidateSessionId()
    {
        if (!$this->IsAudioEvent() || isset($this->data['session']['sessionId'])) {
            parent::ValidateSessionId();
        } else {
            $this->sessionId = null;
        }
    }

    protected function ValidateApplicationId()
    {
        if (!$this->IsAudioEvent()) {
            parent::ValidateApplicationId();
            return;
        }
        $this->ValidateAudioIdentity('application', 'applicationId',
            $this->io->GetAllowedApplicationId(), ApplicationIdNotAllowedException::class);
    }

    private function ValidateAudioIdentity($key, $field, $expected, $exception)
    {
        $contextId = $this->data['context']['System'][$key][$field] ?? null;
        $sessionId = $this->data['session'][$key][$field] ?? null;
        if (!is_string($expected) || $expected === '' || !is_string($contextId)
            || !hash_equals($expected, $contextId)
            || ($sessionId !== null && $sessionId !== $contextId)) {
            throw new $exception();
        }
    }

    protected function ProcessAudioEvent()
    {
        // Only the configured intent attached to this very WebHook can receive events.
        $id = $this->io->GetAudioEventIntentId();
        if (!$id) {
            return Response::Create()->AsAudioEventResponse();
        }
        $intent = InstanceIntent::CreateByInstanceId($this->io, $id);
        $this->intentStack[] = $intent->GetName();
        $this->Debug('Audio callback', $this->GetRequestType());
        if (method_exists($this->io, 'RecordGatewayRoute')) {
            $this->io->RecordGatewayRoute('audio_event', $intent->GetName(), $id);
        }
        return Response::WithAudioEventContext(function () use ($intent) {
            $response = $intent->Execute($this);
            if ($response === null) {
                $response = Response::Create();
            }
            if (!$response instanceof Response) {
                throw new \UnexpectedValueException('Invalid audio callback response');
            }
            return $response->AsAudioEventResponse();
        });
    }

    /** @var WebHookIOModule WebHook I/O module object processing the request. */
    protected $io;

    /**
     * Validates the current request by checking various request data fields.
     * It verifies the user ID and calls the parent method to validate all other fields.
     * @throws InvalidRequestVersionException if the version is invalid.
     * @throws LocaleNotSupportedException if the locale is not known or supported.
     * @throws InvalidRequestIdException if the request ID is invalid.
     * @throws InvalidSessionIdException if the session ID is invalid.
     * @throws ApplicationIdNotAllowedException if the application ID is not allowed.
     * @throws RequestTypeNotSupportedException if the request type is not supported.
     * @throws UserIdNotAllowedException if the user ID is not allowed.
     */
    protected function Validate()
    {
        parent::Validate();
        $this->ValidateUserId();
        if ($this->IsAudioEvent()) {
            $device = $this->data['context']['System']['device']['deviceId'] ?? null;
            if (!is_string($device) || $device === '' || $device === 'deviceId'
                || strlen($device) > 2048) {
                throw new \UnexpectedValueException('Invalid audio callback device');
            }
        }
    }

    /**
     * Validates the user ID field of the request against the allowed user ID.
     * The user ID needs to be configured on the I/O's configuration page.
     * @throws UserIdNotAllowedException if the user ID is not allowed.
     */
    protected function ValidateUserId()
    {
        if ($this->IsAudioEvent()) {
            $this->ValidateAudioIdentity('user', 'userId',
                $this->io->GetAllowedUserId(), UserIdNotAllowedException::class);
            return;
        }
        // Validate User ID
        $id = @$this->data['session']['user']['userId'];
        $this->Debug('User ID Validation', $id);
        if ($id !=  $this->io->GetAllowedUserId()) {
            $this->Debug('User ID Validation', 'User ID is not allowed');
            throw new UserIdNotAllowedException();
        }
    }

    /**
     * Processes Alexa Custom Skill LaunchRequests and returns the response.
     * Checks if a LaunchRequest intent is configured on the WebHook I/O's configuration page and tries to execute it.
     * If none is configured, the parent method is called which tries to execute the built-in LaunchRequest handler
     * class.
     * @return Response Response object generated by the intent.
     * @throws IntentNotFoundException if the intent configured on the I/O's configuration page can not be found.
     * @throws LaunchRequestIntentNotSetException if the I/O does not return an intent class that handles LaunchRequests.
     */
    protected function ProcessLaunchRequest()
    {
        // Get the launch intent instance ID
        $instanceId = $this->io->GetLaunchIntentId();

        // Fall back to module intent if not set
        if (! $instanceId) {
            return parent::ProcessLaunchRequest();
        }

        // Create the intent instance object
        $intent = InstanceIntent::CreateByInstanceId($this->io, $instanceId);

        // Push the intent name to the stack
        $this->intentStack[] = $intent->GetName();

        // Execute the intent
        return $intent->Execute($this);
    }

    /**
     * Processes Alexa Custom Skill IntentRequests and returns the response.
     * Checks if a matching IPS intent instance can be found and executes if. If the user did not create one for the
     * specified intent name, the parent method is called which tries to find a built-in intent handler class.
     * @param string $intentName Intent name as received from the Amazon servers.
     * @return Response Response object generated by the intent.
     * @throws IntentNotFoundException if no matching intent could be found.
     */
    protected function ProcessIntentRequest($intentName)
    {
        try {
            // Create the intent instance object
            $intent = InstanceIntent::CreateByName($this->io, $intentName);

            // Push the intent name to the stack
            $this->intentStack[] = $intent->GetName();
        } catch (IntentNotFoundException $e) {
            // Preserve explicit instance and built-in handlers. Only a missing,
            // verified, top-level audio control can use the configured audio intent.
            if (!$this->intentStack && method_exists($this->io, 'MayUseAudioVoiceFallback')
                && $this->io->MayUseAudioVoiceFallback($this->data, $intentName)) {
                try {
                    $builtIn = ModuleIntent::CreateByName($this->io, $intentName);
                } catch (IntentNotFoundException $missing) {
                    $target = InstanceIntent::CreateByInstanceId($this->io, $this->io->GetAudioEventIntentId());
                    $this->intentStack[] = $intentName;
                    $this->io->RecordGatewayRoute('audio_fallback', $intentName, $target->GetInstanceId());
                    return $target->Execute($this);
                }
                $this->intentStack[] = $builtIn->GetName();
                return $builtIn->Execute($this);
            }
            return parent::ProcessIntentRequest($intentName);
        }

        // Execute the intent
        return $intent->Execute($this);
    }

    /** Opt-in APL dispatch: only one configured handler, never retry an action. */
    protected function ProcessConfiguredAPLEvent()
    {
        if (!$this->io->IsGatewaySignatureVerified()) {
            throw new \RuntimeException('APL request not verified');
        }
        $id = $this->io->GetAPLEventIntentId();
        $intent = InstanceIntent::CreateByInstanceId($this->io, $id);
        $this->intentStack[] = $intent->GetName();
        $this->io->RecordGatewayRoute('apl_explicit', $intent->GetName(), $id);
        return $intent->Execute($this);
    }

}

