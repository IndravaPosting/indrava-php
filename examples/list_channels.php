<?php

require __DIR__ . '/../vendor/autoload.php';

$client = new Indrava\Client(); // INDRAVA_API_KEY

foreach ($client->channels->list() as $channel) {
    echo "{$channel['id']}  {$channel['provider']}  {$channel['name']}\n";
}
