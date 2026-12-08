<?php

require __DIR__ . '/../vendor/autoload.php';

$client = new Indrava\Client();

foreach ($client->pages('posts.list', ['status' => ['scheduled'], 'limit' => 50]) as $post) {
    echo "{$post['id']}  {$post['status']}\n";
}
