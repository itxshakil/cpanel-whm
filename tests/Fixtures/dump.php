<?php

declare(strict_types=1);

// Run in its own process by FinalReviewTest: the dumper must exist before any connection does.

use Itxshakil\CpanelWhm\Data\NewAccount;
use Itxshakil\CpanelWhm\WhmClient;

require dirname(__DIR__, 2).'/vendor/autoload.php';

dump('a dumper built before any connection exists');
dump(WhmClient::connect(['host' => 'a.example', 'token' => 'SECRET-TOKEN']));
dump(new NewAccount('acme', 'acme.example', password: 'SECRET-PASS'));
