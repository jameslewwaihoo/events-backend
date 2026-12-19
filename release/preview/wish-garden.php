<?php

use App\Models\Event;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$backend = dirname(__DIR__).'/backend';
if (getenv('DB_DATABASE') !== $backend.'/database/wish-garden-preview.sqlite' || getenv('DB_CONNECTION') !== 'sqlite') {
    throw new RuntimeException('Use Start Wish Garden.command to start the preview.');
}

if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path === '/preview-ready') {
        echo 'wish-garden';
    } elseif (preg_match('~^/(assets|images)/[\w.-]+$~D', $path)) {
        return false;
    } elseif ($path === '/' || preg_match('~^/e/wedding-preview(/guestbook(/room)?)?/?$~D', $path)) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        readfile($_SERVER['DOCUMENT_ROOT'].'/index.html');
    } elseif (preg_match('~^/api/public/events/wedding-preview(/guestbook|/household-rsvp)?$~D', $path)) {
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = $backend.'/public/index.php';
        if (!str_ends_with($path, '/household-rsvp') || !is_file($backend.'/storage/app/garden-preview.key')) {
            require $backend.'/public/index.php';
            return;
        }

        // Only a successful RSVP or private invitation lookup can issue a preview pass.
        // The public guestbook link remains read-only.
        define('LARAVEL_START', microtime(true));
        require $backend.'/vendor/autoload.php';
        $app = require $backend.'/bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $request = Illuminate\Http\Request::capture();
        $response = $kernel->handle($request);
        if ($response->isSuccessful() && $response instanceof Illuminate\Http\JsonResponse) {
            $data = $response->getData(true);
            $reply = $data['reply'] ?? $data;
            if (!empty($reply['public_wish_avatar']) && !empty($reply['public_wish_token'])) {
                $wish = DB::table('wedding_wishes')->where('submission_id', $reply['public_wish_token'])
                    ->where('event_id', Event::where('slug', 'wedding-preview')->value('id'))
                    ->first(['id', 'name', 'message']);
                if ($wish) {
                    $wish->avatar = $reply['public_wish_avatar'];
                    $payload = base64_encode(json_encode(['wish' => $wish, 'expires' => time() + 28800],
                        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                    $pass = $payload.'.'.hash_hmac('sha256', $payload, file_get_contents($backend.'/storage/app/garden-preview.key'));
                    if (isset($data['reply'])) $data['reply']['garden_pass'] = $pass;
                    else $data['garden_pass'] = $pass;
                    $response->setData($data);
                }
            }
        }
        $response->send();
        $kernel->terminate($request, $response);
    } else {
        http_response_code(404);
    }
    return;
}

require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Sample guests are created once. Reopening the preview preserves any test RSVPs.
DB::transaction(function () {
    $event = Event::firstOrCreate(['slug' => 'wedding-preview'], [
        'title' => 'James & Poh Yee',
        'event_date' => '2027-09-25',
        'status' => Event::STATUS_PUBLISHED,
        'private_rsvp' => true,
    ]);
    $event->update(['avatars_enabled' => true]);
    if (!$event->wasRecentlyCreated) {
        return;
    }

    $names = ['Mei Lin', 'Daniel', 'Priya', 'Aisha', 'Nora', 'Kai', 'Sam', 'Maya', 'Ethan', 'Chloe',
        'Wei', 'Nur', 'Lily', 'Arjun', 'Ben', 'Ivy', 'Rui', 'Alex', 'Amelia'];
    $sampleStyles = [
        'Daniel' => 'side_part', 'Kai' => 'quiff', 'Sam' => 'curls_glasses', 'Ethan' => 'swept_beard',
        'Wei' => 'side_part', 'Arjun' => 'swept_beard', 'Ben' => 'quiff', 'Rui' => 'curls_glasses', 'Alex' => 'side_part',
    ];
    foreach ($names as $index => $name) {
        DB::table('wedding_wishes')->insert([
            'event_id' => $event->id,
            'submission_id' => (string) Str::uuid(),
            'name' => $name,
            'message' => 'Wishing you both lots of joy and adventures together!',
            'avatar' => json_encode([
                'skin' => ['porcelain', 'golden', 'umber', 'deep'][$index % 4],
                'hair' => $sampleStyles[$name] ?? ['crop', 'bob', 'waves', 'bun'][$index % 4],
                'hair_color' => ['espresso', 'chestnut', 'honey', 'silver'][$index % 4],
                'outfit' => ['rose', 'jade', 'sky', 'plum', 'gold', 'navy'][$index % 6],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
});
