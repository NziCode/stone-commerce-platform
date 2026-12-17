<?php
declare(strict_types=1);

use Illuminate\Database\Capsule\Manager;

function pilotDatabase(string $path): Illuminate\Database\Connection
{
    $manager = new Manager();
    $manager->addConnection(['driver' => 'sqlite', 'database' => $path, 'busy_timeout' => 5000]);
    return $manager->getConnection();
}

function installPilotSchema(Illuminate\Database\Connection $db): void
{
    $db->transaction(function () use ($db): void {
        $db->statement('CREATE TABLE pilot_product (id INTEGER PRIMARY KEY, revision INTEGER NOT NULL)');
        $db->statement('CREATE TABLE pilot_refresh (version INTEGER PRIMARY KEY, state TEXT NOT NULL)');
        $db->table('pilot_product')->insert(['id' => 1, 'revision' => 0]);
    });
}
