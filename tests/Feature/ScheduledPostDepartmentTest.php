<?php

namespace Tests\Feature;

use App\Http\Controllers\Midia\ScheduledPostController;
use App\Models\ScheduledPost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScheduledPostDepartmentTest extends TestCase
{
    public function test_department_tabs_and_upc_backfill(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE departments (id INTEGER PRIMARY KEY, name TEXT, status TEXT, deleted_at TEXT)');
        DB::statement("INSERT INTO departments VALUES (5,'Jovens','ativo',NULL),(6,'Senhoras','ativo',NULL),(7,'Mídia','ativo',NULL)");
        DB::statement('CREATE TABLE scheduled_posts (id INTEGER PRIMARY KEY, event_name TEXT, caption TEXT, status TEXT, scheduled_for TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE scheduled_post_destinations (id INTEGER PRIMARY KEY, scheduled_post_id INTEGER)');
        DB::statement('CREATE TABLE instagram_settings (id INTEGER PRIMARY KEY, created_at TEXT, updated_at TEXT)');
        $post = function ($name, $caption, $status = 'agendado') {
            DB::table('scheduled_posts')->insert([
                'event_name' => $name, 'caption' => $caption, 'status' => $status,
                'scheduled_for' => '2027-01-01 08:00:00',
            ]);
        };
        $post('Culto', '• PGI');
        $post('UPC 2027 • Calendário de janeiro • 2027-01-01', "quinta • PGI\r\nsábado • Retiro\nquinta • PGI");
        $post('UPC 2027 • PGI – Pequenos Grupos • 2027-01-07', 'Hoje, 07/01 • Confirme o horário com a liderança.');
        $post('UPC 2027 • Imersão • 2027-02-20', 'Hoje, 20/02 • Confirme o horário com a liderança.');
        $post('UPC 2027 • Calendário de março • 2027-03-01', '• PGI', 'concluido');

        $migration = require database_path('migrations/2026_12_27_180000_add_department_to_scheduled_posts.php');
        $migration->up();
        $migration->up();
        $this->assertSame('• PGI', ScheduledPost::find(1)->caption);
        $this->assertSame(2, substr_count(ScheduledPost::find(2)->caption, '19h30'));
        $this->assertSame('Hoje, 07/01, às 19h30.', ScheduledPost::find(3)->caption);
        $this->assertStringContainsString('Confirme', ScheduledPost::find(4)->caption);
        $this->assertSame('• PGI', ScheduledPost::find(5)->caption);
        ScheduledPost::create(['department_id' => 6, 'event_name' => 'Encontro']);
        $index = fn ($params) => (new ScheduledPostController)->index(Request::create('/', 'GET', $params))->getData();
        $this->assertSame([1], $index([])['posts']->pluck('id')->all());
        $this->assertSame(4, $index(['department' => '5'])['posts']->total());
        $this->assertSame(3, $index(['department' => '5', 'status' => 'agendado'])['posts']->total());
        $this->assertSame([6], $index(['department' => '6'])['posts']->pluck('id')->all());
        $this->assertCount(2, $index([])['departments']);
    }
}
