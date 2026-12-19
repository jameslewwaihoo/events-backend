<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SendRsvpReceipt implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public $backoff = [30, 120];
    public $timeout = 40;
    public int $tries;
    private ?string $commentToken = null;
    private ?array $attendance = null;

    public function __construct(
        private int $rsvpId,
        private string $channel,
        private string $recipient,
        private string $language,
        ?string $commentToken = null,
        ?array $attendance = null,
    ) {
        // A timed-out Twilio submission may already have been accepted.
        $this->tries = $channel === 'whatsapp' ? 1 : 3;
        $this->commentToken = $commentToken;
        $this->attendance = $attendance;
    }

    public function handle(): void
    {
        if ($this->channel === 'whatsapp') {
            $this->sendWhatsapp();

            return;
        }

        $settings = config('services.rsvp_resend');
        $email = [
            'from' => 'James & Poh Yee <'.$settings['from_address'].'>',
            'to' => [$this->recipient],
        ] + $this->emailContent($settings);

        $response = Http::withToken($settings['api_key'])
            ->withHeaders(['Idempotency-Key' => 'wedding-rsvp/'.$this->rsvpId])
            ->withOptions(['connect_timeout' => 5])
            ->timeout(15)
            ->post('https://api.resend.com/emails', $email);

        if (!$response->successful() || !$response->json('id')) {
            throw new RuntimeException('Resend did not accept RSVP receipt '.$this->rsvpId.' (HTTP '.$response->status().').');
        }
    }

    private function emailContent(array $settings): array
    {
        $chinese = $this->language === 'zh';
        $templateId = $chinese ? $settings['chinese_template_id'] : $settings['template_id'];
        if ($this->attendance === null && $this->commentToken === null && filled($templateId)) {
            return ['template' => ['id' => $templateId]];
        }

        [$subject, $message] = $this->emailCopy($chinese);
        $text = [$message];
        $html = '<p>'.$message.'</p>';

        if ($this->attendance['attending'] ?? false) {
            [$date, $location] = $this->weddingDetails($chinese);
            $dateLine = ($chinese ? '日期：' : 'Date: ').$date;
            $venueLine = ($chinese ? '地点：' : 'Venue: ').$location;
            $text[] = $dateLine."\n".$venueLine;
            $html .= '<p>'.htmlspecialchars($dateLine, ENT_QUOTES, 'UTF-8').'<br>'
                .htmlspecialchars($venueLine, ENT_QUOTES, 'UTF-8').'</p>';
        }

        if ($this->commentToken !== null) {
            $baseUrl = rtrim(config('services.invitation.web_url') ?: config('app.url'), '/');
            $url = $baseUrl.'/e/james-and-poh-yee/guestbook?comment='.$this->commentToken;
            $label = $chinese ? '查看你的祝福留言' : 'Read your wish';
            $text[] = $label.":\n".$url;
            $html .= '<p><a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'">'.$label.'</a></p>';
        }

        $text[] = 'James & Poh Yee';
        $email = ['subject' => $subject, 'text' => implode("\n\n", $text)];
        if ($this->attendance !== null || $this->commentToken !== null) {
            $email['html'] = $html.'<p>James &amp; Poh Yee</p>';
        }

        return $email;
    }

    private function emailCopy(bool $chinese): array
    {
        if ($this->attendance === null) {
            return $chinese
                ? ['我们已收到您的婚礼回复', '我们已收到您的婚礼回复，谢谢您告知我们！']
                : ['We’ve received your wedding RSVP', 'We’ve received your RSVP. Thank you for letting us know!'];
        }

        if ($this->attendance['attending']) {
            return $chinese
                ? ['婚礼出席已确认，期待与你见面！', '谢谢你确认出席！我们很开心能和你一起庆祝这个特别的日子。']
                : ['Your wedding RSVP is confirmed', 'Thank you for saying yes! We’re so happy you’ll be there to celebrate with us.'];
        }

        return $chinese
            ? ['谢谢你回复我们的婚礼邀请', '谢谢你告诉我们这次无法出席。婚礼当天我们会想念你，也期待下次相聚。']
            : ['Thank you for your wedding RSVP', 'Thank you for letting us know you can’t join us. We’ll miss you on our wedding day and hope to see you soon.'];
    }

    private function weddingDetails(bool $chinese): array
    {
        $undecided = $chinese ? '待公布' : 'To be announced';
        $date = $this->attendance['date'];
        $location = preg_replace('/\s+/u', ' ', $this->attendance['location']);

        return [$date ? Carbon::parse($date)->format($chinese ? 'Y年n月j日' : 'l, j F Y') : $undecided, $location ?: $undecided];
    }

    private function sendWhatsapp(): void
    {
        $settings = config('services.rsvp_whatsapp');
        $attending = $this->attendance['attending'] ?? false;
        $prefix = $this->attendance === null ? '' : ($attending ? 'attending_' : 'declined_');
        $chineseTemplate = $settings['chinese_'.$prefix.'content_sid'] ?? null;
        $chinese = $this->language === 'zh' && filled($chineseTemplate);
        $template = $chinese ? $chineseTemplate : $settings[$prefix.'content_sid'];
        $comment = $this->commentToken ?? 'all';
        $variables = [1 => $comment];
        if ($attending) {
            [$date, $location] = $this->weddingDetails($chinese);
            $variables = [1 => $date, 2 => $location, 3 => $comment];
        }

        $response = Http::asForm()
            ->withBasicAuth($settings['api_key'], $settings['api_secret'])
            ->withOptions(['connect_timeout' => 5])
            ->timeout(15)
            ->post('https://api.twilio.com/2010-04-01/Accounts/'.$settings['account_sid'].'/Messages.json', [
                'To' => 'whatsapp:'.$this->recipient,
                'MessagingServiceSid' => $settings['messaging_service_sid'],
                'ContentSid' => $template,
                'ContentVariables' => json_encode($variables, JSON_THROW_ON_ERROR),
            ]);

        if (!$response->successful() || !$response->json('sid')) {
            throw new RuntimeException('Twilio did not accept RSVP receipt '.$this->rsvpId.' (HTTP '.$response->status().').');
        }
    }
}
