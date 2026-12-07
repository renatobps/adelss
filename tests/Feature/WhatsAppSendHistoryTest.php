<?php

namespace Tests\Feature;

use App\Models\NotificacaoEnviada;
use App\Services\WhatsAppSendHistory;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsAppSendHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        Schema::create('notificacoes_enviadas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('member_id')->nullable();
            $table->string('telefone')->nullable();
            $table->string('tipo_notificacao')->default('custom');
            $table->string('origem')->nullable();
            $table->text('mensagem');
            $table->timestamp('data_envio')->nullable();
            $table->string('status')->default('pendente');
            $table->string('whatsapp_message_id')->nullable();
            $table->json('resposta_api')->nullable();
            $table->integer('tentativas')->default(0);
            $table->text('erro_detalhes')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('notificacoes_enviadas');
        parent::tearDown();
    }

    public function test_grava_sucesso_e_erro_no_historico(): void
    {
        $history = app(WhatsAppSendHistory::class);

        $history->record('5561999999999', 'Olá igreja', ['success' => true, 'data' => ['id' => 'ABC']], 'custom');
        $history->record('5561888888888', 'Falhou', ['success' => false, 'error' => 'timeout'], 'custom');

        $this->assertSame(2, NotificacaoEnviada::count());
        $this->assertSame(1, NotificacaoEnviada::where('status', 'enviada')->count());
        $this->assertSame(1, NotificacaoEnviada::where('status', 'erro')->count());
        $this->assertNotNull(NotificacaoEnviada::where('status', 'erro')->value('erro_detalhes'));
    }

    public function test_explicit_instance_group_listing_and_text_send_preserve_jid_token_and_history(): void
    {
        config(['whatsapp.api_url' => 'https://whatsapp.example.test', 'whatsapp.api_key' => 'global-token']);
        Cache::put('whatsapp.active_instance_id', 'original-instance');
        Http::preventStrayRequests();
        Http::fake([
            'whatsapp.example.test/instance/all' => Http::response(['data' => [
                ['id' => 'church', 'name' => 'Igreja', 'connected' => true, 'token' => 'church-token'],
                ['id' => 'offline', 'name' => 'Offline', 'connected' => false, 'token' => 'offline-token'],
            ]]),
            'whatsapp.example.test/group/list' => Http::response(['groups' => [
                ['JID' => '120363001@g.us', 'Name' => 'Juventude+'],
                ['jid' => '120363002-123@g.us', 'subject' => 'Outro grupo'],
                ['jid' => '5561999990000@s.whatsapp.net', 'name' => 'Não é grupo'],
            ]]),
            'whatsapp.example.test/send/text' => Http::response(['success' => true, 'id' => 'RANKING-1']),
        ]);
        $service = app(WhatsAppService::class);
        $groups = $service->listGroupsNaInstancia('church');
        $this->assertTrue($groups['success']); $this->assertCount(2, $groups['groups']);
        $this->assertFalse($service->listGroupsNaInstancia('offline')['success']);
        $this->assertFalse($service->listGroupsNaInstancia('unknown')['success']);
        $this->assertFalse($service->enviarMensagemNaInstancia('offline', '120363001@g.us', 'Top 5', 'rifa_ranking')['success']);
        $this->assertTrue($service->enviarMensagemNaInstancia('church', '120363001@g.us', 'Top 5', 'rifa_ranking')['success']);
        $this->assertTrue($service->enviarMensagemNaInstancia('church', '(61) 99999-0000', 'Olá', 'rifa_message')['success']);
        $requests = Http::recorded(fn ($request) => str_ends_with($request->url(), '/group/list') || str_ends_with($request->url(), '/send/text'));
        $this->assertCount(3, $requests);
        foreach ($requests as [$request]) {
            $this->assertTrue($request->hasHeader('apikey', 'church-token'));
            $this->assertTrue($request->hasHeader('instanceId', 'church'));
        }
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/send/text') && $request['number'] === '120363001@g.us');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/send/text') && $request['number'] === '5561999990000');
        $this->assertSame('120363001@g.us', NotificacaoEnviada::where('tipo_notificacao', 'rifa_ranking')->where('status', 'enviada')->value('telefone'));
        $this->assertSame('original-instance', Cache::get('whatsapp.active_instance_id'));
    }
}
