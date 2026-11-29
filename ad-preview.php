<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function adPreview(string $channel, string $event): array {
    $id = 'synthetic-beautyflow-' . $event;
    $url = 'https://example.invalid/beautyflow-marketing/';
    $time = time();
    if (in_array($channel, ['openai_pixel','openai_capi'], true)) {
        [$type,$data] = match ($event) {
            'page_view' => ['page_viewed',['type'=>'contents']],
            'form_submit' => ['lead_created',['type'=>'customer_action']],
            default => ['custom',['type'=>'custom']],
        };
        $custom = $type === 'custom' ? ['custom_event_name'=>$event] : [];
        if ($channel === 'openai_pixel') return ['oaiq','measure',$type,$data,['event_id'=>$id]+$custom];
        return ['validate_only'=>true,'events'=>[
            ['id'=>$id,'type'=>$type,'timestamp_ms'=>$time*1000,'action_source'=>'web','source_url'=>$url,'data'=>$data]+$custom,
        ]];
    }
    if (in_array($channel,['meta_pixel','meta_capi'],true)) {
        $type = match ($event) {'page_view'=>'PageView','form_submit'=>'Lead',default=>$event};
        if ($channel === 'meta_pixel') {
            return ['fbq', in_array($type,['PageView','Lead'],true) ? 'track' : 'trackCustom',$type,new stdClass(),['eventID'=>$id]];
        }
        return ['data'=>[['event_id'=>$id,'event_name'=>$type,'event_time'=>$time,'action_source'=>'website',
            'event_source_url'=>$url,'user_data'=>['client_user_agent'=>'Synthetic test fixture','external_id'=>hash('sha256','synthetic-beautyflow')]]]];
    }
    if ($channel === 'ga4') {
        $type = match ($event) {'form_submit'=>'generate_lead','qualified_lead'=>'qualify_lead',default=>$event};
        return ['client_id'=>'123456789.123456789','validation_behavior'=>'ENFORCE_RECOMMENDATIONS',
            'events'=>[['name'=>$type,'params'=>$type==='page_view' ? ['page_location'=>$url] : new stdClass()]]];
    }
    if ($channel === 'google_ads' && $event === 'form_submit') {
        return ['gtag','event','conversion',['send_to'=>'AW-000000000/SYNTHETIC','transaction_id'=>$id]];
    }
    if ($channel === 'google_enhanced' && $event === 'qualified_lead') {
        return ['validateOnly'=>true,'encoding'=>'HEX','destinations'=>[
            ['operatingAccount'=>['accountType'=>'GOOGLE_ADS','accountId'=>'0000000000'],'productDestinationId'=>'000000000'],
        ],'consent'=>['adUserData'=>'CONSENT_GRANTED','adPersonalization'=>'CONSENT_DENIED'],'events'=>[
            ['eventTimestamp'=>gmdate('c',$time),'transactionId'=>$id,'adIdentifiers'=>['gclid'=>'synthetic-gclid'],
                'userData'=>['userIdentifiers'=>[['emailAddress'=>hash('sha256','synthetic@example.invalid')]]]],
        ]];
    }
    return [];
}
