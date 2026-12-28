<?php
/**
 * Patami IPS Framework — gateway diagnostics and compatibility tools, 2026-12-27.
 * Copyright (C) 2026 Andreas Walder
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
namespace Patami\IPS\Services\Alexa\Skills\Custom;

/** Only structural information, never request bodies, spoken text, IDs or stream URLs. */
final class GatewayDiagnostics
{
    const MAX_EVENTS = 60;
    const VOICE_CONTROLS = array('AMAZON.NextIntent', 'AMAZON.PreviousIntent',
        'AMAZON.PauseIntent', 'AMAZON.ResumeIntent', 'AMAZON.StartOverIntent',
        'AMAZON.ShuffleOnIntent', 'AMAZON.ShuffleOffIntent',
        'AMAZON.LoopOnIntent', 'AMAZON.LoopOffIntent');
    const STANDARD_AUDIO_INTENTS = array('AMAZON.NextIntent', 'AMAZON.PreviousIntent',
        'AMAZON.PauseIntent', 'AMAZON.ResumeIntent', 'AMAZON.StopIntent',
        'AMAZON.CancelIntent', 'AMAZON.RepeatIntent', 'AMAZON.StartOverIntent',
        'AMAZON.ShuffleOnIntent', 'AMAZON.ShuffleOffIntent', 'AMAZON.LoopOnIntent',
        'AMAZON.LoopOffIntent');

    public static function Name($name)
    {
        return is_string($name) && preg_match('/\A(?:AMAZON\.)?[A-Za-z][A-Za-z0-9_]{0,99}\z/D',$name)
            ? $name : '';
    }

    /** Verify explicit identities in at least one source, and reject conflicting copies. */
    public static function MatchesIdentity(array $data, $app, $user, $requireContext = false)
    {
        $session = $data['session'] ?? array();
        $context = $data['context']['System'] ?? array();
        if (!is_array($session) || !is_array($context)) return false;
        foreach (array('application'=>array('applicationId',$app),'user'=>array('userId',$user)) as $key=>$parts) {
            list($field,$expected)=$parts;
            if (!is_string($expected) || $expected==='') return false;
            $s=$session[$key][$field]??null;
            $c=$context[$key][$field]??null;
            if ($requireContext && $c===null) return false;
            if ($s===null && $c===null) return false;
            foreach (array($s,$c) as $actual) {
                if ($actual!==null && (!is_string($actual) || !hash_equals($expected,$actual))) return false;
            }
        }
        return true;
    }

    public static function IsVoiceCandidate(array $data)
    {
        $name=$data['request']['intent']['name']??null;
        $token=$data['context']['AudioPlayer']['token']??null;
        $device=$data['context']['System']['device']['deviceId']??null;
        return ($data['request']['type']??null)==='IntentRequest'
            && in_array($name,self::VOICE_CONTROLS,true)
            && is_string($token) && $token!=='' && strlen($token)<=1024
            && is_string($device) && $device!=='' && $device!=='deviceId' && strlen($device)<=2048;
    }

    public static function RequestInfo($data)
    {
        $data=is_array($data)?$data:array();
        $type=$data['request']['type']??null;
        $known=array('LaunchRequest','IntentRequest','SessionEndedRequest','Alexa.Presentation.APL.UserEvent',
            'System.ExceptionEncountered','Alexa.Presentation.APL.LoadIndexListData',
            'Alexa.Presentation.APL.LoadTokenListData','Alexa.Presentation.APL.RuntimeError');
        $interfaces=$data['context']['System']['device']['supportedInterfaces']??array();
        $interfaces=is_array($interfaces)?$interfaces:array();
        $knownInterfaces=array('AudioPlayer','PlaybackController','Display','VideoApp',
            'Alexa.Presentation.APL','Alexa.Presentation.APLA','Alexa.Presentation.HTML');
        $error=$data['request']['error']['type']??null;
        $args=$data['request']['arguments']??array();
        $widget=WebHookRequest::IsWidgetEnvelope($data);
        $package=$data['request']['payload']['packageId']??$data['request']['packageId']??null;
        $commands=array('pair','refresh','rule','open','pause','resume','previous','next','stop');
        return array(
            'widget'=>$widget,
            'widgetKind'=>$widget&&is_array($args)&&in_array($args[1]??null,array('blinds','lights','music'),true)?$args[1]:'',
            'widgetCommand'=>$widget&&is_array($args)&&in_array($args[2]??null,$commands,true)?$args[2]:'',
            'widgetPackage'=>in_array($package,WebHookRequest::WIDGET_PACKAGES,true)?$package:'',
            'type'=>in_array($type,$known,true)||WebHookRequest::IsAudioEventType($type)||in_array($type,WebHookRequest::WIDGET_LIFECYCLE_TYPES,true)?$type:'other',
            'intent'=>self::Name($data['request']['intent']['name']??null),
            'session'=>isset($data['session']['sessionId']),
            'device'=>isset($data['context']['System']['device']['deviceId']),
            'audioToken'=>isset($data['request']['token'])&&WebHookRequest::IsAudioEventType($type)
                || isset($data['context']['AudioPlayer']['token']),
            'interfaces'=>array_values(array_intersect($knownInterfaces,array_keys($interfaces))),
            'errorType'=>in_array($error,array('INVALID_RESPONSE','INVALID_RESPONSE_FORMAT','DEVICE_COMMUNICATION_ERROR',
                'INTERNAL_ERROR','MEDIA_ERROR_UNKNOWN','MEDIA_ERROR_INVALID_REQUEST','MEDIA_ERROR_SERVICE_UNAVAILABLE',
                'MEDIA_ERROR_INTERNAL_SERVER_ERROR','MEDIA_ERROR_INTERNAL_DEVICE_ERROR'),true)?$error:'',
            'aplArguments'=>($type==='Alexa.Presentation.APL.UserEvent' && is_array($data['request']['arguments']??null))
                ? count($data['request']['arguments']):0
        );
    }

    public static function ResponseInfo($data)
    {
        $response=is_array($data)?($data['response']??array()):array();
        if (!is_array($response)) $response=array();
        $directives=array();
        foreach ((array)($response['directives']??array()) as $d) {
            $type=is_array($d)?($d['type']??null):null;
            if (is_string($type) && preg_match('/\A(?:AudioPlayer|Alexa\.Presentation\.APL|Alexa\.Presentation\.APLA|Alexa\.Presentation\.HTML|VideoApp|Display|Dialog|Hint)\.[A-Za-z]{1,60}\z/D',$type))
                $directives[]=$type;
            else $directives[]='other';
            if (count($directives)>=16) break;
        }
        return array('directives'=>$directives,'speech'=>isset($response['outputSpeech']),
            'endSession'=>isset($response['shouldEndSession'])?(bool)$response['shouldEndSession']:null);
    }

    public static function Append(array $history,array $event)
    {
        $history[]=$event;
        return array_slice($history,-self::MAX_EVENTS);
    }

    public static function SafeDebug($tag,$message)
    {
        if ($tag==='Incoming Request Data') return json_encode(self::RequestInfo(json_decode((string)$message,true)));
        if ($tag==='Outgoing Response Data') return json_encode(self::ResponseInfo(json_decode((string)$message,true)));
        if (is_string($tag) && preg_match('/(?:slots?|attributes?|consent|authorization|access.?token|device.?id|user.?id|application.?id|request.?id|session.?id|API endpoint|source IP|APL.*arguments|trace|unexpected output|script (?:parse|execute) error|system\.exceptionencountered|buffer|last response)/i',$tag))
            return '[Details geschützt]';
        return $message;
    }
}
