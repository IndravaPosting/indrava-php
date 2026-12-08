<?php

require __DIR__ . '/../vendor/autoload.php';

$client = new Indrava\Client();

$channelId = $argv[1] ?? throw new InvalidArgumentException('usage: schedule_post.php <channelId> <image-file>');
$media = $client->upload(file_get_contents($argv[2]), basename($argv[2]), 'image/png');

$post = $client->posts->save(
    [
        'action' => 'schedule',
        'scheduledAt' => (new DateTimeImmutable('+1 day'))->format(DATE_ATOM),
        'parts' => [['text' => 'Hello from the PHP SDK', 'mediaIds' => [$media['id']]]],
        'targets' => [['channelId' => $channelId]],
    ],
    ['idempotencyKey' => bin2hex(random_bytes(8))],
);
echo "Created {$post['id']}\n";
