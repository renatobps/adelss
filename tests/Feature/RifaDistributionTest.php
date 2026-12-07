<?php

namespace Tests\Feature;

use App\Models\Cartela;
use App\Models\ConfiguracaoMensagem;
use App\Models\Department;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Rifa;
use App\Models\User;
use App\Services\RifaService;
use App\Services\RifaCartelaMensagemService;
use App\Services\VendaRifaService;
use App\Services\WhatsAppService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RifaDistributionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password');
            $t->boolean('is_admin')->default(false); $t->unsignedBigInteger('member_id')->nullable(); $t->timestamps();
        });
        Schema::create('departments', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('status')->default('ativo'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('members', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('phone')->nullable(); $t->string('status')->default('ativo');
            $t->unsignedBigInteger('department_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('events', function (Blueprint $t) {
            $t->id(); $t->dateTime('start_date'); $t->dateTime('end_date')->nullable();
        });
        Schema::create('department_members', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('member_id'); $t->unsignedBigInteger('department_id');
            $t->unsignedBigInteger('department_role_id')->nullable(); $t->timestamps();
        });
        foreach ([
            '2026_02_09_100006_create_configuracoes_mensagens_table.php',
            '2026_04_22_112744_create_rifas_table.php', '2026_04_22_112745_create_numeros_rifa_table.php',
            '2026_04_22_112745_create_rifa_vendas_table.php', '2026_04_22_112746_create_cartelas_table.php',
            '2026_04_22_112747_create_cartela_numero_table.php', '2026_11_14_130000_add_department_and_seller_to_rifas.php',
            '2026_11_14_140000_create_rifa_vendedores_table.php',
            '2026_11_14_150000_add_pix_details_to_rifas.php',
            '2026_11_16_120000_add_soft_deletes_to_rifas.php',
            '2026_12_07_120000_add_modelo_cartela_to_rifas.php',
        ] as $migration) (require database_path('migrations/'.$migration))->up();
        Http::preventStrayRequests();
    }

    private function admin(): User
    {
        return User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => Hash::make('password'), 'is_admin' => true]);
    }

    public function test_delete_button_removes_rifa_from_management_and_preserves_sales_history(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $rifa = $this->rifa($department);
        app(VendaRifaService::class)->registrarVendaRapida($rifa, [
            'numero_ids' => [$rifa->numeros()->first()->id], 'vendedor_id' => $ana->id, 'comprador_nome' => 'Comprador',
        ]);
        $this->actingAs($this->admin())->get(route('rifas.index'))->assertOk()->assertSee('Excluir rifa');
        $this->get(route('rifas.show', $rifa))->assertOk()->assertSee('Excluir rifa')
            ->assertSee('Arrecadação prevista')->assertSee('R$ 230,00');
        $this->delete(route('rifas.destroy', $rifa))->assertRedirect(route('rifas.index'))->assertSessionHas('success');
        $this->assertNull(Rifa::find($rifa->id));
        $this->assertTrue(Rifa::withTrashed()->findOrFail($rifa->id)->trashed());
        $this->assertSame(23, DB::table('numeros_rifa')->where('rifa_id', $rifa->id)->count());
        $this->assertSame(5, DB::table('cartelas')->where('rifa_id', $rifa->id)->count());
        $this->assertSame(1, DB::table('rifa_vendas')->where('rifa_id', $rifa->id)->count());
        $this->get(route('rifas.index'))->assertOk()->assertViewHas('rifas', fn ($items) => $items->isEmpty());
        $this->get(route('rifas.show', $rifa))->assertNotFound();
        $this->get(route('rifas.cartelas.index', $rifa))->assertNotFound();
        $this->post(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 5])->assertNotFound();
        $this->delete(route('rifas.destroy', $rifa))->assertNotFound();
    }

    public function test_admin_pode_editar_rifa_existente_pela_lista(): void
    {
        $rifa = $this->rifa();
        $url = route('rifas.edit', $rifa);

        $this->actingAs($this->admin())->get(route('rifas.index'))
            ->assertOk()->assertSee('Editar rifa')->assertSee($url, false);
        $this->get($url)->assertOk()->assertSee('name="modelo_cartela"', false);
    }

    public function test_user_without_delete_permission_cannot_see_delete_button_or_delete_rifa(): void
    {
        $user = User::create(['name' => 'Leitor', 'email' => 'leitor@example.test', 'password' => Hash::make('password')]);
        $user->setRelation('permissions', collect([new Permission(['key' => 'rifas.index.view'])]));
        $user->setRelation('member', null); $rifa = $this->rifa();
        $this->actingAs($user)->get(route('rifas.index'))->assertOk()->assertDontSee('Excluir rifa')->assertDontSee('Editar rifa');
        $this->deleteJson(route('rifas.destroy', $rifa))->assertForbidden();
        $this->assertNotNull(Rifa::find($rifa->id));
    }

    public function test_ranking_preview_counts_only_sold_numbers_in_this_rifa_and_keeps_historical_sellers(): void
    {
        $rifa = $this->rifa(null, ['quantidade_numeros' => 60]);
        $expected = [];
        foreach (['Zeca' => 8, 'Ana' => 7, 'Bia' => 7, 'Caio' => 5, 'Dani' => 4, 'Eli' => 3] as $name => $count) {
            $seller = $this->member(null, $name);
            $ids = $rifa->numeros()->where('status', 'disponivel')->limit($count)->pluck('id');
            $rifa->numeros()->whereIn('id', $ids)->update(['status' => 'vendido', 'vendedor_id' => $seller->id]);
            if ($name === 'Zeca') $seller->delete();
            $expected[] = ['nome' => $name, 'quantidade' => $count];
        }
        $reserved = $this->member(null, 'Somente reservas');
        $rifa->numeros()->where('status', 'disponivel')->update(['status' => 'reservado', 'vendedor_id' => $reserved->id]);
        $rifa->numeros()->where('status', 'vendido')->orderBy('id')->first()->update(['vendedor_id' => null]); // Sold without seller is not a ranked seller.
        $expected[0]['quantidade'] = 7;
        $expected = [$expected[1], $expected[2], $expected[0], $expected[3], $expected[4]];
        $other = $this->rifa();
        $other->numeros()->update(['status' => 'vendido', 'vendedor_id' => $reserved->id]);
        $service = app(\App\Services\RifaRankingService::class);
        $this->assertSame($expected, $service->top5($rifa)->all());
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('listInstances')->once()->andReturn([
            ['id' => 'church', 'name' => 'Igreja', 'connected' => true, 'token' => 'token-secreto'],
            ['id' => 'offline', 'name' => 'Desconectada', 'connected' => false, 'token' => 'offline-token'],
            ['id' => 'no-token', 'name' => 'Sem token', 'connected' => true],
        ]);
        $whatsapp->shouldNotReceive('enviarMensagemNaInstancia');
        $this->actingAs($this->admin())->get(route('rifas.ranking-whatsapp.create', $rifa))->assertOk()
            ->assertViewHas('ranking', fn ($items) => $items->all() === $expected)
            ->assertSee('Juventude+')->assertSee('Igreja')->assertDontSee('token-secreto')->assertDontSee('Desconectada')
            ->assertDontSee('Sem token')->assertSee('1º — Ana · 7 números vendidos')->assertDontSee('Somente reservas');
        $this->get(route('rifas.show', $rifa))->assertOk()->assertSee(route('rifas.ranking-whatsapp.create', $rifa), false);
        Http::assertNothingSent();
    }

    public function test_ranking_send_checks_group_membership_and_sends_the_exact_preview_with_the_selected_instance(): void
    {
        $rifa = $this->rifa(); $seller = $this->member(null, 'Ana');
        $rifa->numeros()->first()->update(['status' => 'vendido', 'vendedor_id' => $seller->id]);
        $service = app(\App\Services\RifaRankingService::class);
        $message = $service->mensagem($rifa, $service->top5($rifa));
        $before = DB::table('numeros_rifa')->get()->toJson();
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('listGroupsNaInstancia')->twice()->with('church')->andReturn(['success' => true, 'groups' => [
            ['jid' => '120363001@g.us', 'name' => 'Juventude+'], ['jid' => '120363002@g.us', 'name' => 'Juventude+'],
        ]]);
        $whatsapp->shouldReceive('enviarMensagemNaInstancia')->once()->with('church', '120363002@g.us', $message, 'rifa_ranking')->andReturn(['success' => true]);
        $this->actingAs($this->admin())->getJson(route('rifas.ranking-whatsapp.groups', [$rifa, 'instance_id' => 'church']))
            ->assertOk()->assertJsonCount(2, 'groups')->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson(route('rifas.ranking-whatsapp.send', $rifa), [
            'instance_id' => 'church', 'group_jid' => '120363002@g.us', 'preview_hash' => hash('sha256', $message),
            'message' => 'Este texto do navegador não deve ser enviado.',
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertSame($before, DB::table('numeros_rifa')->get()->toJson());
        $this->assertSame(0, $rifa->vendas()->count());
    }

    public function test_ranking_rejects_stale_preview_missing_sales_and_unknown_group_without_sending(): void
    {
        $rifa = $this->rifa(); $seller = $this->member(null, 'Ana');
        $service = app(\App\Services\RifaRankingService::class);
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('listGroupsNaInstancia')->once()->with('church')->andReturn(['success' => true, 'groups' => []]);
        $whatsapp->shouldReceive('listGroupsNaInstancia')->once()->with('offline')->andReturn(['success' => false, 'error' => 'Instância desconectada.']);
        $whatsapp->shouldNotReceive('enviarMensagemNaInstancia');
        $this->actingAs($this->admin());
        $url = route('rifas.ranking-whatsapp.send', $rifa);
        $payload = ['instance_id' => 'church', 'group_jid' => '120363001@g.us', 'preview_hash' => str_repeat('a', 64)];
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('message', 'Esta rifa ainda não tem vendas com vendedor identificado para gerar o ranking.');
        $rifa->numeros()->first()->update(['status' => 'vendido', 'vendedor_id' => $seller->id]);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('message', 'O ranking mudou. Atualize a página para conferir a nova prévia antes de enviar.');
        $payload['preview_hash'] = hash('sha256', $service->mensagem($rifa, $service->top5($rifa)));
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('message', 'O grupo não está disponível na instância selecionada. Carregue os grupos novamente.');
        $this->postJson($url, array_merge($payload, ['group_jid' => '5561999990000']))->assertUnprocessable()->assertJsonValidationErrors('group_jid');
        $this->postJson($url, array_merge($payload, ['instance_id' => 'offline']))->assertUnprocessable()->assertJsonPath('message', 'Instância desconectada.');
        Http::assertNothingSent();
    }

    public function test_ranking_requires_rifa_edit_permission_for_preview_groups_and_send(): void
    {
        $rifa = $this->rifa();
        $user = User::create(['name' => 'Leitor', 'email' => 'ranking-reader@example.test', 'password' => Hash::make('password')]);
        $user->setRelation('permissions', collect([new Permission(['key' => 'rifas.index.view'])]));
        $user->setRelation('member', null);
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldNotReceive('listInstances'); $whatsapp->shouldNotReceive('listGroupsNaInstancia'); $whatsapp->shouldNotReceive('enviarMensagemNaInstancia');
        $this->actingAs($user)->getJson(route('rifas.ranking-whatsapp.create', $rifa))->assertForbidden();
        $this->getJson(route('rifas.ranking-whatsapp.groups', [$rifa, 'instance_id' => 'church']))->assertForbidden();
        $this->postJson(route('rifas.ranking-whatsapp.send', $rifa), [])->assertForbidden();
        $this->get(route('rifas.show', $rifa))->assertOk()->assertDontSee('Enviar Top 5 ao grupo');
        $user->setRelation('permissions', collect([new Permission(['key' => 'rifas.index.edit'])]));
        $whatsapp->shouldReceive('listGroupsNaInstancia')->once()->with('church')->andReturn(['success' => true, 'groups' => []]);
        $this->actingAs($user)->getJson(route('rifas.ranking-whatsapp.groups', [$rifa, 'instance_id' => 'church']))->assertOk();
    }

    public function test_ranking_reports_provider_failure_and_uncertain_delivery_without_claiming_success(): void
    {
        $rifa = $this->rifa(); $seller = $this->member(null, 'Ana');
        $rifa->numeros()->first()->update(['status' => 'vendido', 'vendedor_id' => $seller->id]);
        $service = app(\App\Services\RifaRankingService::class);
        $payload = ['instance_id' => 'church', 'group_jid' => '120363001@g.us', 'preview_hash' => hash('sha256', $service->mensagem($rifa, $service->top5($rifa)))];
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('listGroupsNaInstancia')->twice()->andReturn(['success' => true, 'groups' => [['jid' => '120363001@g.us', 'name' => 'Juventude+']]]);
        $whatsapp->shouldReceive('enviarMensagemNaInstancia')->once()->andReturn(['success' => false, 'error' => 'Envio não permitido no grupo.']);
        $this->actingAs($this->admin())->postJson(route('rifas.ranking-whatsapp.send', $rifa), $payload)->assertUnprocessable()->assertJsonPath('message', 'Envio não permitido no grupo.');
        $whatsapp->shouldReceive('enviarMensagemNaInstancia')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('Timeout'));
        $this->postJson(route('rifas.ranking-whatsapp.send', $rifa), $payload)->assertStatus(502)->assertJsonPath('message', 'O WhatsApp não confirmou o envio. Confira o histórico e o grupo antes de repetir.');
    }

    private function department(): Department
    {
        return Department::create(['name' => 'Jovens', 'status' => 'ativo']);
    }

    private function member(?Department $department, string $name, array $attributes = []): Member
    {
        return Member::create(array_merge(['name' => $name, 'status' => 'ativo', 'phone' => '(61) 99999-0000', 'department_id' => $department?->id], $attributes));
    }

    private function rifa(?Department $department = null, array $attributes = []): Rifa
    {
        return app(RifaService::class)->criarComNumerosECartelas(array_merge([
            'nome' => 'Rifa da Juventude', 'quantidade_numeros' => 23, 'numeros_por_cartela' => 5,
            'valor_numero' => 10, 'status' => 'ativa', 'department_id' => $department?->id,
        ], $attributes));
    }

    public function test_cartelas_are_balanced_between_active_department_members_without_duplicates(): void
    {
        $department = $this->department();
        $ana = $this->member($department, 'Ana');
        $department->members()->attach($ana); // Same member through both kinds of membership.
        $bia = $this->member(null, 'Bia'); $department->members()->attach($bia);
        $this->member($department, 'Inativo', ['status' => 'inativo']);
        $deleted = $this->member($department, 'Excluído'); $deleted->delete();
        $this->member(null, 'Outro departamento');
        $rifa = $this->rifa($department);
        $counts = $rifa->cartelas()->get()->countBy('vendedor_id');
        $this->assertSame(3, $counts[$ana->id]); $this->assertSame(2, $counts[$bia->id]);
        $this->assertCount(2, $counts);
        $this->assertSame(23, $rifa->numeros()->where('status', 'disponivel')->count());
        $this->assertSame(0, $rifa->numeros()->whereNotNull('vendedor_id')->count());
        $this->assertSame(23, DB::table('cartela_numero')->distinct()->count('numero_id'));
        $this->assertSame(0, app(RifaService::class)->distribuirCartelas($rifa));
        Http::assertNothingSent();
    }

    public function test_creation_rolls_back_when_selected_department_has_no_active_members(): void
    {
        $this->actingAs($this->admin())->post(route('rifas.store'), [
            'nome' => 'Sem vendedores', 'quantidade_numeros' => 10, 'numeros_por_cartela' => 5,
            'valor_numero' => 10, 'status' => 'ativa', 'department_id' => $this->department()->id,
        ])->assertSessionHasErrors('department_id');
        $this->assertSame(0, Rifa::count()); $this->assertSame(0, Cartela::count());
        $this->assertSame(0, DB::table('numeros_rifa')->count());
    }

    public function test_creation_without_department_preserves_legacy_behavior(): void
    {
        $rifa = $this->rifa();
        $this->assertSame(5, $rifa->cartelas()->whereNull('vendedor_id')->count());
        $this->assertSame(23, $rifa->numeros()->count());
    }

    public function test_pix_key_and_receiver_are_saved_displayed_edited_and_can_be_cleared(): void
    {
        $data = ['nome' => 'Rifa PIX', 'quantidade_numeros' => 10, 'numeros_por_cartela' => 5, 'valor_numero' => 10, 'status' => 'ativa',
            'pix_chave' => ' pix@example.test ', 'pix_recebedor' => ' Titular da rifa '];
        $this->actingAs($this->admin())->post(route('rifas.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $rifa = Rifa::firstOrFail();
        $this->assertSame('pix@example.test', $rifa->pix_chave); $this->assertSame('Titular da rifa', $rifa->pix_recebedor);
        $this->get(route('rifas.show', $rifa))->assertOk()->assertSee('pix@example.test')->assertSee('Titular da rifa');
        $this->get(route('rifas.edit', $rifa))->assertOk()->assertSee('name="pix_chave"', false)->assertSee('value="pix@example.test"', false);
        $this->put(route('rifas.update', $rifa), array_merge($data, ['pix_chave' => 'nova@example.test', 'pix_recebedor' => 'Novo titular']))->assertSessionHasNoErrors();
        $this->assertSame('nova@example.test', $rifa->fresh()->pix_chave); $this->assertSame('Novo titular', $rifa->fresh()->pix_recebedor);
        $this->get(route('rifas.cartelas.imprimir', $rifa))->assertOk()->assertSee('nova@example.test')->assertSee('Novo titular');
        $this->put(route('rifas.update', $rifa), array_merge($data, ['pix_chave' => '', 'pix_recebedor' => '']))->assertSessionHasNoErrors();
        $this->assertNull($rifa->fresh()->pix_chave); $this->assertNull($rifa->fresh()->pix_recebedor);
    }

    public function test_modelo_enviado_gera_cartela_png_para_baixar_e_imprimir(): void
    {
        Storage::fake('local');
        $this->actingAs($this->admin())->post(route('rifas.store'), [
            'nome' => 'Rifa com imagem', 'quantidade_numeros' => 25, 'numeros_por_cartela' => 25,
            'valor_numero' => 2, 'status' => 'ativa',
            'pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular da rifa',
            'modelo_cartela' => UploadedFile::fake()->image('modelo.png', 580, 1043),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $rifa = Rifa::firstOrFail();
        $cartela = $rifa->cartelas()->firstOrFail();
        Storage::disk('local')->assertExists($rifa->modelo_cartela);

        $url = route('rifas.cartelas.pdf', [$rifa, $cartela]);
        $this->get($url)->assertOk()->assertDownload('rifa-'.$rifa->id.'-cartela-'.$cartela->id.'.png');
        $png = $this->get($url.'?visualizar=1')->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
        $tamanho = getimagesizefromstring($png);
        $this->assertSame([580, 1043], [$tamanho[0], $tamanho[1]]);
        $this->get(route('rifas.cartelas.imprimir', $rifa))->assertOk()->assertSee($url.'?visualizar=1');
    }

    public function test_pix_requires_key_and_receiver_together_on_create_and_update(): void
    {
        $this->actingAs($this->admin());
        $data = ['nome' => 'Rifa', 'quantidade_numeros' => 10, 'numeros_por_cartela' => 5, 'valor_numero' => 10, 'status' => 'ativa'];
        $this->post(route('rifas.store'), $data + ['pix_chave' => 'pix@example.test'])->assertSessionHasErrors('pix_recebedor');
        $this->post(route('rifas.store'), $data + ['pix_recebedor' => 'Titular'])->assertSessionHasErrors('pix_chave');
        $this->assertSame(0, Rifa::count());
        $rifa = $this->rifa();
        $this->put(route('rifas.update', $rifa), $data + ['pix_chave' => 'pix@example.test'])->assertSessionHasErrors('pix_recebedor');
        $this->assertNull($rifa->fresh()->pix_chave);
    }

    public function test_old_rifas_can_be_edited_without_pix_details(): void
    {
        $rifa = $this->rifa();
        $this->actingAs($this->admin())->put(route('rifas.update', $rifa), ['nome' => 'Nome atualizado', 'valor_numero' => 10, 'status' => 'ativa'])->assertSessionHasNoErrors();
        $this->assertSame('Nome atualizado', $rifa->fresh()->nome);
        $this->assertNull($rifa->fresh()->pix_chave); $this->assertNull($rifa->fresh()->pix_recebedor);
    }

    public function test_configuration_menu_saves_message_without_changing_other_notification_templates(): void
    {
        ConfiguracaoMensagem::create(['tipo_notificacao' => 'outra_notificacao', 'template' => 'Não alterar', 'ativo' => true]);
        $this->actingAs($this->admin())->get(route('rifas.configuracao.edit'))->assertOk()
            ->assertSee('Configuração')->assertSee('Mensagem de envio das cartelas')->assertSee('{nome}');
        $this->put(route('rifas.configuracao.update'), ['template' => "Olá, {nome}!\nSeguem suas cartelas de {rifa}.", 'tipo_notificacao' => 'outra_notificacao'])
            ->assertSessionHasNoErrors()->assertRedirect(route('rifas.configuracao.edit'));
        $this->assertSame("Olá, {nome}!\nSeguem suas cartelas de {rifa}.", ConfiguracaoMensagem::getTemplate(RifaCartelaMensagemService::TIPO));
        $this->assertSame('Não alterar', ConfiguracaoMensagem::getTemplate('outra_notificacao'));
    }

    public function test_message_configuration_rejects_blank_unknown_variables_and_excessive_length(): void
    {
        $this->actingAs($this->admin());
        foreach (['', 'Olá {nome_inexistente}', str_repeat('a', 2001)] as $text) {
            $this->put(route('rifas.configuracao.update'), ['template' => $text])->assertSessionHasErrors('template');
        }
        $this->assertNull(ConfiguracaoMensagem::getTemplate(RifaCartelaMensagemService::TIPO));
    }

    public function test_custom_message_replaces_variables_as_plain_text(): void
    {
        $ana = $this->member(null, 'Ana');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$ana->id], 'pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular', 'data_sorteio' => '2026-12-01']);
        ConfiguracaoMensagem::create(['tipo_notificacao' => RifaCartelaMensagemService::TIPO,
            'template' => '{nome}|{rifa}|{cartelas}|{quantidade_cartelas}|{valor_numero}|{data_sorteio}|{chave_pix}|{recebedor_pix}|<?php echo 123; ?>', 'ativo' => true]);
        $message = app(RifaCartelaMensagemService::class)->gerar($rifa, $ana, $rifa->cartelas()->orderBy('id')->get(), 'cadastrada');
        $this->assertSame('Ana|Rifa da Juventude|Cartela 1, Cartela 2, Cartela 3, Cartela 4, Cartela 5|5|R$ 10,00|01/12/2026|pix@example.test|Titular|<?php echo 123; ?>', $message);
    }

    public static function messageChoices(): array
    {
        return ['default single' => ['padrao', false], 'custom single' => ['cadastrada', false],
            'default bulk' => ['padrao', true], 'custom bulk' => ['cadastrada', true]];
    }

    /** @dataProvider messageChoices */
    public function test_single_and_bulk_sends_honor_message_choice(string $choice, bool $bulk): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $this->member($department, 'Bia');
        $rifa = $this->rifa($department, ['pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular']);
        ConfiguracaoMensagem::create(['tipo_notificacao' => RifaCartelaMensagemService::TIPO,
            'template' => 'Mensagem especial para {nome}: {rifa} ({quantidade_cartelas})', 'ativo' => true]);
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->with('a4')->andReturnSelf(); $pdf->shouldReceive('output')->once()->andReturn('%PDF-test');
        Pdf::shouldReceive('loadView')->once()->andReturn($pdf);
        $whatsapp = \Mockery::mock(WhatsAppService::class);
        $whatsapp->shouldReceive('isConfigurado')->once()->andReturn(true);
        $whatsapp->shouldReceive('enviarDocumentoArquivo')->once()->with($ana->phone, \Mockery::any(), \Mockery::any(), \Mockery::on(function ($caption) use ($choice, $bulk) {
            if ($choice === 'cadastrada') return $caption === 'Mensagem especial para Ana: Rifa da Juventude ('.($bulk ? '3' : '1').')';
            return str_contains($caption, 'Olá, Ana!') && str_contains($caption, 'pix@example.test') && !str_contains($caption, 'Mensagem especial');
        }))->andReturn(['success' => true]);
        $this->app->instance(WhatsAppService::class, $whatsapp);
        $this->actingAs($this->admin());
        $url = $bulk ? route('rifas.cartelas.whatsapp-vendedor', [$rifa, $ana]) : route('rifas.cartelas.whatsapp', [$rifa, $rifa->cartelas()->where('vendedor_id', $ana->id)->first()]);
        $response = $this->postJson($url, ['mensagem_tipo' => $choice]);
        if ($bulk) $response->assertOk()->assertJson(['success' => true]);
        else $response->assertRedirect()->assertSessionHas('success');
        Http::assertNothingSent();
    }

    public function test_missing_custom_message_and_invalid_choice_never_send_anything(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana');
        $rifa = $this->rifa($department, ['pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular']);
        $whatsapp = \Mockery::mock(WhatsAppService::class); $whatsapp->shouldNotReceive('enviarDocumentoArquivo');
        $this->app->instance(WhatsAppService::class, $whatsapp);
        Pdf::shouldReceive('loadView')->never();
        $this->actingAs($this->admin());
        foreach ([route('rifas.cartelas.whatsapp-vendedor', [$rifa, $ana]), route('rifas.cartelas.whatsapp', [$rifa, $rifa->cartelas()->first()])] as $url) {
            foreach (['cadastrada', 'invalida', ['padrao']] as $choice) {
                $this->postJson($url, ['mensagem_tipo' => $choice])->assertStatus(422)->assertJsonValidationErrors('mensagem_tipo');
            }
        }
        $this->assertSame(0, $rifa->cartelas()->whereNotNull('whatsapp_enviado_em')->count());
        Http::assertNothingSent();
    }

    public function test_individual_members_receive_cards_without_a_department_and_new_numbers_use_same_roster(): void
    {
        $ana = $this->member(null, 'Ana'); $bia = $this->member(null, 'Bia'); $this->member(null, 'Não selecionado');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$ana->id, $bia->id]]);
        $this->assertNull($rifa->department_id);
        $this->assertSame([$ana->id, $bia->id], $rifa->membrosVendedores(false)->pluck('members.id')->all());
        $counts = $rifa->cartelas()->get()->countBy('vendedor_id');
        $this->assertSame(3, $counts[$ana->id]); $this->assertSame(2, $counts[$bia->id]);
        app(RifaService::class)->adicionarNumeros($rifa, 5);
        $this->assertSame(3, $rifa->cartelas()->where('vendedor_id', $bia->id)->count());
        $this->assertSame(0, $rifa->cartelas()->whereNull('vendedor_id')->count());
        Http::assertNothingSent();
    }

    public function test_department_and_individual_member_lists_are_combined_without_duplicate_sellers(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $bia = $this->member(null, 'Bia');
        $rifa = $this->rifa($department, ['vendedor_ids' => [$ana->id, $bia->id]]);
        $this->assertSame([$ana->id, $bia->id], $rifa->membrosVendedores(false)->pluck('members.id')->all());
        $this->assertSame(2, $rifa->cartelas()->distinct()->count('vendedor_id'));
        $this->assertSame(5, $rifa->cartelas()->count());
    }

    public function test_create_route_validates_and_persists_manual_sellers(): void
    {
        $ana = $this->member(null, 'Ana');
        $this->actingAs($this->admin())->post(route('rifas.store'), [
            'nome' => 'Rifa manual', 'quantidade_numeros' => 10, 'numeros_por_cartela' => 5,
            'valor_numero' => 10, 'status' => 'ativa', 'vendedor_ids' => [$ana->id], 'atualizar_vendedores' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect(route('rifas.show', Rifa::firstOrFail()));
        $rifa = Rifa::firstOrFail();
        $this->assertSame(1, $rifa->vendedoresSelecionados()->count());
        $this->assertSame(2, $rifa->cartelas()->where('vendedor_id', $ana->id)->count());
        $this->get(route('rifas.edit', $rifa))->assertOk()->assertSee('Adicionar vendedores da lista de membros')
            ->assertSee('id="rifa-member-'.$ana->id.'" value="'.$ana->id.'" checked', false);
    }

    public function test_manual_seller_selection_rejects_inactive_deleted_and_duplicate_ids_on_create(): void
    {
        $inactive = $this->member(null, 'Inativo', ['status' => 'inativo']);
        $deleted = $this->member(null, 'Excluído'); $deleted->delete(); $active = $this->member(null, 'Ativo');
        $this->actingAs($this->admin());
        foreach ([[$inactive->id], [$deleted->id], [$active->id, $active->id]] as $ids) {
            $this->post(route('rifas.store'), [
                'nome' => 'Inválida', 'quantidade_numeros' => 10, 'numeros_por_cartela' => 5,
                'valor_numero' => 10, 'status' => 'ativa', 'vendedor_ids' => $ids,
            ])->assertSessionHasErrors();
        }
        $this->assertSame(0, Rifa::count());
    }

    public function test_edit_adds_members_for_future_distribution_without_reassigning_existing_cards(): void
    {
        $ana = $this->member(null, 'Ana'); $bia = $this->member(null, 'Bia');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$ana->id]]);
        $previous = $rifa->cartelas()->pluck('vendedor_id', 'id')->all();
        $this->actingAs($this->admin())->put(route('rifas.update', $rifa), [
            'nome' => $rifa->nome, 'valor_numero' => 10, 'status' => 'ativa', 'atualizar_vendedores' => 1,
            'vendedor_ids' => [$ana->id, $bia->id],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($previous, $rifa->cartelas()->pluck('vendedor_id', 'id')->all());
        app(RifaService::class)->adicionarNumeros($rifa, 5);
        $this->assertSame($bia->id, $rifa->cartelas()->latest('id')->first()->vendedor_id);
    }

    public function test_edit_omission_preserves_manual_roster_and_explicit_empty_selection_clears_it(): void
    {
        $ana = $this->member(null, 'Ana');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$ana->id], 'status' => 'finalizada']);
        $data = ['nome' => $rifa->nome, 'valor_numero' => 10, 'status' => 'finalizada'];
        $this->actingAs($this->admin())->put(route('rifas.update', $rifa), $data)->assertSessionHasNoErrors();
        $this->assertSame(1, $rifa->vendedoresSelecionados()->count());
        $this->put(route('rifas.update', $rifa), $data + ['atualizar_vendedores' => 1])->assertSessionHasNoErrors();
        $this->assertSame(0, $rifa->vendedoresSelecionados()->count());
    }

    public function test_manually_selected_seller_can_sell_but_unselected_member_cannot(): void
    {
        $ana = $this->member(null, 'Ana'); $other = $this->member(null, 'Outro');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$ana->id]]);
        $this->actingAs($this->admin());
        $data = ['numero_ids' => [$rifa->numeros()->first()->id], 'comprador_nome' => 'Comprador'];
        $this->post(route('rifas.vendas.rapida.store', $rifa), $data + ['vendedor_id' => $other->id])->assertSessionHasErrors('vendedor_id');
        $this->post(route('rifas.vendas.rapida.store', $rifa), $data + ['vendedor_id' => $ana->id])->assertRedirect();
        $this->assertSame(1, DB::table('rifa_vendas')->count());
    }

    public function test_removing_individual_selection_preserves_old_cards_and_excludes_seller_from_future_distribution(): void
    {
        $ana = $this->member(null, 'Ana'); $bia = $this->member(null, 'Bia');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$ana->id, $bia->id]]);
        app(RifaService::class)->atualizar($rifa, ['vendedor_ids' => [$ana->id]]);
        $this->assertSame([$ana->id], $rifa->membrosVendedores(false)->pluck('members.id')->all());
        $this->assertSame([$ana->id, $bia->id], $rifa->membrosVendedores()->pluck('members.id')->all());
        app(RifaService::class)->adicionarNumeros($rifa, 5);
        $this->assertSame($ana->id, $rifa->cartelas()->latest('id')->first()->vendedor_id);
        $this->assertSame(2, $rifa->cartelas()->where('vendedor_id', $bia->id)->count());
    }

    public function test_create_and_expand_routes_generate_and_distribute_new_cards(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana');
        $this->actingAs($this->admin())->post(route('rifas.store'), [
            'nome' => 'Nova rifa', 'quantidade_numeros' => 10, 'numeros_por_cartela' => 5,
            'valor_numero' => 10, 'status' => 'ativa', 'department_id' => $department->id,
        ])->assertSessionHasNoErrors()->assertRedirect(route('rifas.show', Rifa::firstOrFail()));
        $rifa = Rifa::firstOrFail();
        $this->post(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 5])->assertSessionHasNoErrors()->assertRedirect(route('rifas.cartelas.index', $rifa));
        $this->assertSame(3, $rifa->cartelas()->where('vendedor_id', $ana->id)->count());
        $this->assertSame(15, $rifa->fresh()->quantidade_numeros);
        Http::assertNothingSent();
    }

    public function test_large_card_generation_uses_all_numbers_once(): void
    {
        $rifa = $this->rifa(null, ['quantidade_numeros' => 1200, 'numeros_por_cartela' => 1200]);
        $this->assertSame(1200, $rifa->cartelas()->first()->numeros()->count());
        $this->assertSame(1200, DB::table('cartela_numero')->distinct()->count('numero_id'));
    }

    public function test_sales_for_department_rifa_reject_sellers_from_other_departments(): void
    {
        $department = $this->department(); $this->member($department, 'Ana'); $outsider = $this->member(null, 'Outro');
        $rifa = $this->rifa($department);
        $this->actingAs($this->admin())->post(route('rifas.vendas.rapida.store', $rifa), [
            'numero_ids' => [$rifa->numeros()->first()->id], 'vendedor_id' => $outsider->id, 'comprador_nome' => 'Comprador',
        ])->assertSessionHasErrors('vendedor_id');
        $this->assertSame(0, DB::table('rifa_vendas')->count());
        $this->assertSame(23, $rifa->numeros()->where('status', 'disponivel')->count());
    }

    public function test_new_numbers_are_rolled_back_when_department_has_no_active_sellers(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $rifa = $this->rifa($department);
        $ana->update(['status' => 'inativo']);
        $this->actingAs($this->admin())->post(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 5])->assertSessionHasErrors('department_id');
        $this->assertSame(23, $rifa->fresh()->quantidade_numeros);
        $this->assertSame(5, $rifa->cartelas()->count());
    }

    public function test_legacy_distribution_preserves_sold_reserved_and_already_assigned_cards(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana');
        $rifa = $this->rifa(); $cartelas = $rifa->cartelas()->orderBy('id')->get();
        $cartelas[0]->numeros()->first()->update(['status' => 'vendido', 'vendedor_id' => $ana->id, 'comprador_nome' => 'Comprador']);
        $cartelas[1]->numeros()->first()->update(['status' => 'reservado']);
        $cartelas[2]->update(['vendedor_id' => $ana->id]);
        $rifa->update(['department_id' => $department->id]);
        $this->assertSame(2, app(RifaService::class)->distribuirCartelas($rifa));
        $this->assertNull($cartelas[0]->fresh()->vendedor_id); $this->assertNull($cartelas[1]->fresh()->vendedor_id);
        $this->assertSame($ana->id, $cartelas[2]->fresh()->vendedor_id);
    }

    public function test_added_numbers_continue_sequence_without_changing_partial_cards_or_sales(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $this->member($department, 'Bia');
        $rifa = $this->rifa($department); $before = $rifa->cartelas()->with('numeros')->get();
        $numero = $rifa->numeros()->first();
        app(VendaRifaService::class)->registrarVendaRapida($rifa, ['numero_ids' => [$numero->id], 'vendedor_id' => $ana->id, 'comprador_nome' => 'Comprador']);
        $saleBefore = $numero->fresh()->getAttributes();
        app(RifaService::class)->adicionarNumeros($rifa, 7);
        $this->assertSame(30, $rifa->fresh()->quantidade_numeros);
        $this->assertSame(30, $rifa->numeros()->count()); $this->assertSame(7, $rifa->cartelas()->count());
        $this->assertSame('0030', $rifa->numeros()->orderByDesc('id')->first()->numero);
        foreach ($before as $cartela) {
            $this->assertSame($cartela->vendedor_id, $cartela->fresh()->vendedor_id);
            $this->assertSame($cartela->numeros->pluck('id')->all(), $cartela->numeros()->pluck('numeros_rifa.id')->all());
        }
        $this->assertSame($saleBefore, $numero->fresh()->getAttributes());
        $this->assertSame(30, DB::table('cartela_numero')->distinct()->count('numero_id'));
        $this->assertSame(0, $rifa->cartelas()->whereNull('vendedor_id')->count());
    }

    public function test_number_sequence_crosses_digit_boundary_without_renumbering_existing_numbers(): void
    {
        $rifa = $this->rifa(null, ['quantidade_numeros' => 2, 'numeros_por_cartela' => 2]);
        $rifa->numeros()->orderByDesc('id')->first()->update(['numero' => '9999']);
        app(RifaService::class)->adicionarNumeros($rifa, 2);
        $this->assertSame(['0001', '9999', '10000', '10001'], $rifa->numeros()->orderBy('id')->pluck('numero')->all());
    }

    public function test_closed_rifas_and_limit_overflow_reject_addition_without_changes(): void
    {
        $this->actingAs($this->admin()); $rifa = $this->rifa();
        $this->post(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 100000])->assertSessionHasErrors('quantidade');
        $rifa->update(['status' => 'finalizada']);
        $this->post(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 1])->assertSessionHasErrors('quantidade');
        $this->assertSame(23, $rifa->numeros()->count()); $this->assertSame(5, $rifa->cartelas()->count());
    }

    public function test_department_cannot_be_changed_after_distribution(): void
    {
        $department = $this->department(); $this->member($department, 'Ana'); $rifa = $this->rifa($department);
        $this->actingAs($this->admin())->put(route('rifas.update', $rifa), [
            'nome' => $rifa->nome, 'valor_numero' => 10, 'status' => 'ativa', 'department_id' => null,
        ])->assertSessionHasErrors('department_id');
        $this->assertSame($department->id, $rifa->fresh()->department_id);
    }

    public function test_views_offer_department_assignment_pdf_whatsapp_and_seller_filter(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $bia = $this->member($department, 'Bia');
        $rifa = $this->rifa($department);
        $this->actingAs($this->admin())->get(route('rifas.create'))->assertOk()->assertSee('Departamento responsável');
        $this->get(route('rifas.show', $rifa))->assertOk()->assertSee('Adicionar números');
        $this->get(route('rifas.cartelas.index', [$rifa, 'vendedor_id' => $ana->id]))->assertOk()
            ->assertSee('Enviar por WhatsApp')->assertSee('Baixar cartela em PDF')
            ->assertViewHas('cartelas', fn ($cards) => $cards->count() === 3 && $cards->every(fn ($c) => $c->vendedor_id === $ana->id));
    }

    public function test_pdf_contains_numbers_and_seller_without_buyer_details(): void
    {
        $department = $this->department(); $this->member($department, 'Ana');
        $rifa = $this->rifa($department, ['pix_chave' => 'pix@example.test', 'pix_recebedor' => 'ADEL & Juventude']);
        $cartela = $rifa->cartelas()->with('numeros', 'vendedor')->first();
        $cartela->numeros()->first()->update(['comprador_nome' => 'Nome privado', 'comprador_telefone' => 'Telefone privado']);
        $html = view('rifas.cartelas.pdf', compact('rifa', 'cartela'))->render();
        $this->assertStringContainsString('Ana', $html); $this->assertStringContainsString('0001', $html);
        $this->assertStringContainsString('pix@example.test', $html); $this->assertStringContainsString('ADEL &amp; Juventude', $html);
        $this->assertStringNotContainsString('Nome privado', $html); $this->assertStringNotContainsString('Telefone privado', $html);
        $response = $this->actingAs($this->admin())->get(route('rifas.cartelas.pdf', [$rifa, $cartela]));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public static function whatsappResults(): array
    {
        return ['success' => [true], 'failure' => [false]];
    }

    /** @dataProvider whatsappResults */
    public function test_whatsapp_sends_only_assigned_card_to_seller_and_tracks_confirmed_send(bool $success): void
    {
        $department = $this->department(); $this->member($department, 'Ana');
        $rifa = $this->rifa($department, ['pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular PIX']);
        $cartela = $rifa->cartelas()->first(); $temporaryPath = null;
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class); $pdf->shouldReceive('setPaper')->with('a4')->andReturnSelf(); $pdf->shouldReceive('output')->once()->andReturn('%PDF-fake');
        Pdf::shouldReceive('loadView')->once()->with('rifas.cartelas.pdf', \Mockery::on(fn ($data) => $data['cartela']->id === $cartela->id))->andReturn($pdf);
        $whatsapp = \Mockery::mock(WhatsAppService::class);
        $whatsapp->shouldReceive('isConfigurado')->once()->andReturn(true);
        $whatsapp->shouldReceive('enviarDocumentoArquivo')->once()->with('(61) 99999-0000', \Mockery::on(function ($path) use (&$temporaryPath) {
            $temporaryPath = $path; return is_file($path) && file_get_contents($path) === '%PDF-fake';
        }), 'rifa-'.$rifa->id.'-cartela-'.$cartela->id.'.pdf', \Mockery::on(fn ($caption) => str_contains($caption, 'Ana') && str_contains($caption, '10,00') && str_contains($caption, 'pix@example.test') && str_contains($caption, 'Titular PIX')))->andReturn(['success' => $success]);
        $this->app->instance(WhatsAppService::class, $whatsapp);
        $this->actingAs($this->admin())->from(route('rifas.cartelas.index', $rifa))
            ->post(route('rifas.cartelas.whatsapp', [$rifa, $cartela]))->assertRedirect(route('rifas.cartelas.index', $rifa))->assertSessionHas($success ? 'success' : 'error');
        $this->assertSame($success, $cartela->fresh()->whatsapp_enviado_em !== null);
        $this->assertFileDoesNotExist($temporaryPath); Http::assertNothingSent();
    }

    public function test_whatsapp_cannot_send_card_from_another_rifa_or_without_seller_phone(): void
    {
        $rifa = $this->rifa(); $other = $this->rifa(); $cartela = $rifa->cartelas()->first();
        $whatsapp = \Mockery::mock(WhatsAppService::class); $whatsapp->shouldNotReceive('enviarDocumentoArquivo');
        $this->app->instance(WhatsAppService::class, $whatsapp);
        $this->actingAs($this->admin())->post(route('rifas.cartelas.whatsapp', [$other, $cartela]))->assertNotFound();
        $this->post(route('rifas.cartelas.whatsapp', [$rifa, $cartela]))->assertSessionHas('error');
        $this->get(route('rifas.cartelas.pdf', [$other, $cartela]))->assertNotFound();
    }

    public function test_bulk_recipient_list_covers_all_cards_and_identifies_members_without_phone(): void
    {
        $department = $this->department(); $this->member($department, 'Ana'); $this->member($department, 'Bia', ['phone' => null]);
        $rifa = $this->rifa($department, ['quantidade_numeros' => 70, 'pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular PIX']);
        $response = $this->actingAs($this->admin())->getJson(route('rifas.cartelas.destinatarios', $rifa));
        $response->assertOk()->assertJsonCount(2, 'destinatarios')->assertHeader('Cache-Control', 'no-store, private');
        $people = collect($response->json('destinatarios'))->keyBy('nome');
        $this->assertSame(7, $people['Ana']['cartelas']); $this->assertTrue($people['Ana']['pode_enviar']);
        $this->assertSame(7, $people['Bia']['cartelas']); $this->assertFalse($people['Bia']['pode_enviar']);
        Http::assertNothingSent();
    }

    /** @dataProvider whatsappResults */
    public function test_bulk_pdf_only_contains_recipient_cards_with_pix_and_marks_only_confirmed_sends(bool $success): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $bia = $this->member($department, 'Bia');
        $rifa = $this->rifa($department, ['pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular PIX']);
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->with('a4')->andReturnSelf(); $pdf->shouldReceive('output')->once()->andReturn('%PDF-batch');
        Pdf::shouldReceive('loadView')->once()->with('rifas.cartelas.pdf', \Mockery::on(function ($data) use ($ana, $rifa) {
            $this->assertCount(3, $data['cartelas']);
            $this->assertTrue($data['cartelas']->every(fn ($c) => $c->vendedor_id === $ana->id && $c->rifa_id === $rifa->id));
            $html = view('rifas.cartelas.pdf', $data)->render();
            $this->assertSame(3, substr_count($html, 'pix@example.test'));
            $this->assertSame(3, substr_count($html, 'Titular PIX'));
            $this->assertStringNotContainsString('Bia', $html);
            return true;
        }))->andReturn($pdf);
        $path = null; $whatsapp = \Mockery::mock(WhatsAppService::class);
        $whatsapp->shouldReceive('isConfigurado')->once()->andReturn(true);
        $whatsapp->shouldReceive('enviarDocumentoArquivo')->once()->with($ana->phone, \Mockery::on(function ($value) use (&$path) {
            $path = $value; return file_get_contents($value) === '%PDF-batch';
        }), 'rifa-'.$rifa->id.'-vendedor-'.$ana->id.'.pdf', \Mockery::on(fn ($caption) => str_contains($caption, 'pix@example.test')))->andReturn(['success' => $success]);
        $this->app->instance(WhatsAppService::class, $whatsapp);
        $this->actingAs($this->admin())->postJson(route('rifas.cartelas.whatsapp-vendedor', [$rifa, $ana]))
            ->assertStatus($success ? 200 : 422)->assertJson(['success' => $success]);
        $this->assertSame($success ? 3 : 0, $rifa->cartelas()->where('vendedor_id', $ana->id)->whereNotNull('whatsapp_enviado_em')->count());
        $this->assertSame(0, $rifa->cartelas()->where('vendedor_id', $bia->id)->whereNotNull('whatsapp_enviado_em')->count());
        $this->assertFileDoesNotExist($path); Http::assertNothingSent();
    }

    public function test_mensagem_da_rifa_usa_apenas_vendedores_vinculados(): void
    {
        $vendedor = $this->member(null, 'Vendedor vinculado');
        $fora = $this->member(null, 'Pessoa de fora');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$vendedor->id]]);
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('listInstances')->once()->andReturn([
            ['id' => 'instancia-a', 'name' => 'Igreja', 'connected' => true, 'token' => 'token-ficticio'],
        ]);
        $whatsapp->shouldReceive('enviarMensagemNaInstancia')->once()
            ->with('instancia-a', $vendedor->phone, 'Aviso da rifa', 'rifa_message')->andReturn(['success' => true]);

        $this->actingAs($this->admin())->get(route('rifas.show', $rifa))
            ->assertOk()->assertSee('Enviar WhatsApp aos vendedores');
        $this->get(route('rifas.sellers-message.create', $rifa))
            ->assertOk()->assertSee('Selecionar todos com WhatsApp')->assertSee('Vendedor vinculado')
            ->assertDontSee('Pessoa de fora')->assertDontSee('token-ficticio');

        $url = route('rifas.sellers-message.send', $rifa);
        $dados = ['instance_id' => 'instancia-a', 'message' => 'Aviso da rifa'];
        $this->postJson($url, $dados + ['member_id' => $fora->id])->assertNotFound();
        $this->postJson($url, $dados + ['member_id' => $vendedor->id])->assertOk()->assertJsonPath('success', true);
    }

    public function test_rifa_message_variables_are_listed_and_personalized_for_each_seller_with_only_their_cards(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(10, 0));
        $ana = $this->member(null, 'Ana Clara'); $bia = $this->member(null, 'Bia Silva');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$ana->id, $bia->id], 'pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular', 'data_sorteio' => '2026-12-25']);
        $other = $this->rifa(null, ['vendedor_ids' => [$ana->id], 'nome' => 'Outra rifa', 'quantidade_numeros' => 5]);
        $other->cartelas()->update(['identificador' => 'Cartela de outra rifa']);
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('listInstances')->once()->andReturn([['id' => 'instancia-a', 'name' => 'Igreja', 'connected' => true, 'token' => 'segredo']]);
        $template = 'Olá {nome} ({primeiro_nome})! {telefone}|{rifa}|{cartelas}|{quantidade_cartelas}|{valor_numero}|{data_sorteio}|{chave_pix}|{recebedor_pix}|{data}|{dia}';
        foreach ([$ana, $bia] as $seller) {
            $cards = $rifa->cartelas()->where('vendedor_id', $seller->id)->orderBy('id')->pluck('identificador');
            $expected = 'Olá '.$seller->name.' ('.explode(' ', $seller->name)[0].')! '.$seller->phone.'|'.$rifa->nome.'|'.$cards->implode(', ').'|'.$cards->count().'|R$ 10,00|25/12/2026|pix@example.test|Titular|07/12/2026|07';
            $whatsapp->shouldReceive('enviarMensagemNaInstancia')->once()->with('instancia-a', $seller->phone, $expected, 'rifa_message')->andReturn(['success' => true]);
        }
        $this->actingAs($this->admin());
        $response = $this->get(route('rifas.sellers-message.create', $rifa))->assertOk()->assertSee('Variáveis disponíveis')->assertDontSee('segredo');
        foreach (['{nome}', '{primeiro_nome}', '{telefone}', '{rifa}', '{cartelas}', '{quantidade_cartelas}', '{valor_numero}', '{data_sorteio}', '{chave_pix}', '{recebedor_pix}', '{data}', '{dia}'] as $variable) {
            $response->assertSee('data-message-variable="'.$variable.'"', false);
        }
        foreach ([$ana, $bia] as $seller) {
            $this->postJson(route('rifas.sellers-message.send', $rifa), ['member_id' => $seller->id, 'instance_id' => 'instancia-a', 'message' => $template])
                ->assertOk()->assertJsonPath('success', true);
        }
        $this->travelBack();
    }

    public function test_rifa_message_variables_reject_unknown_tokens_and_oversized_expanded_messages_without_sending(): void
    {
        $seller = $this->member(null, 'Pessoa com nome comprido');
        $rifa = $this->rifa(null, ['vendedor_ids' => [$seller->id]]);
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldNotReceive('enviarMensagemNaInstancia');
        $this->actingAs($this->admin());
        $url = route('rifas.sellers-message.send', $rifa);
        $data = ['member_id' => $seller->id, 'instance_id' => 'instancia-a'];
        foreach (['Olá {variavel_inexistente}', '{departamento}', str_repeat('a', 3990).'{nome}'] as $message) {
            $this->postJson($url, $data + ['message' => $message])->assertUnprocessable()->assertJsonValidationErrors('message');
        }
    }

    public function test_rifa_message_handles_missing_optional_data_and_does_not_interpret_tokens_in_member_names(): void
    {
        $seller = $this->member(null, 'Ana {rifa}');
        $rifa = $this->rifa(null, ['nome' => 'Rifa de teste', 'vendedor_ids' => [$seller->id], 'status' => 'finalizada']);
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('enviarMensagemNaInstancia')->once()
            ->with('instancia-a', $seller->phone, 'Ana {rifa}|Ana|Rifa de teste|A definir|||Nenhuma cartela atribuída|0', 'rifa_message')
            ->andReturn(['success' => true]);
        $this->actingAs($this->admin())->postJson(route('rifas.sellers-message.send', $rifa), [
            'member_id' => $seller->id, 'instance_id' => 'instancia-a',
            'message' => '{nome}|{primeiro_nome}|{rifa}|{data_sorteio}|{chave_pix}|{recebedor_pix}|{cartelas}|{quantidade_cartelas}',
        ])->assertOk();
    }

    public function test_envio_individual_e_em_lote_usam_o_token_da_instancia_escolhida(): void
    {
        Storage::fake('local');
        config(['whatsapp.api_url' => 'https://whatsapp.example.test', 'whatsapp.api_key' => 'token-global', 'whatsapp.instance_id' => 'instancia-padrao']);
        Http::fake([
            'whatsapp.example.test/instance/all' => Http::response(['data' => [
                ['id' => 'instancia-escolhida', 'name' => 'Igreja', 'connected' => true, 'token' => 'token-da-igreja'],
                ['id' => 'offline', 'name' => 'Offline', 'connected' => false, 'token' => 'token-offline'],
            ]]),
            'whatsapp.example.test/send/media' => Http::response(['success' => true]),
        ]);

        $departamento = $this->department();
        $vendedor = $this->member($departamento, 'Vendedor');
        $rifa = $this->rifa($departamento, [
            'quantidade_numeros' => 5, 'pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular',
            'modelo_cartela' => UploadedFile::fake()->image('arte.png', 580, 1043),
        ]);
        $cartela = $rifa->cartelas()->firstOrFail();

        $this->actingAs($this->admin())->getJson(route('rifas.cartelas.instancias', $rifa))
            ->assertExactJson(['instancias' => [['id' => 'instancia-escolhida', 'nome' => 'Igreja']]]);

        $dados = ['instancia_id' => 'instancia-escolhida', 'mensagem_tipo' => 'padrao'];
        $this->post(route('rifas.cartelas.whatsapp', [$rifa, $cartela]), $dados)->assertSessionHas('success');
        $this->postJson(route('rifas.cartelas.whatsapp-vendedor', [$rifa, $vendedor]), $dados)
            ->assertOk()->assertJsonPath('success', true);
        $this->postJson(route('rifas.cartelas.whatsapp-vendedor', [$rifa, $vendedor]), ['instancia_id' => 'offline'])
            ->assertStatus(422)->assertJsonPath('success', false);

        $envios = Http::recorded(fn ($request) => str_ends_with($request->url(), '/send/media'));
        $this->assertCount(2, $envios);
        foreach ($envios as [$request]) {
            $this->assertTrue($request->hasHeader('apikey', 'token-da-igreja'));
            $this->assertTrue($request->hasHeader('instanceId', 'instancia-escolhida'));
            $this->assertSame('image', $request['type']);
        }
    }

    public function test_bulk_send_requires_pix_and_cannot_access_seller_cards_from_another_rifa(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana'); $rifa = $this->rifa($department);
        $other = $this->rifa(null, ['pix_chave' => 'pix@example.test', 'pix_recebedor' => 'Titular']);
        $this->actingAs($this->admin())->getJson(route('rifas.cartelas.destinatarios', $rifa))->assertStatus(422);
        $this->postJson(route('rifas.cartelas.whatsapp-vendedor', [$rifa, $ana]))->assertStatus(422);
        $this->postJson(route('rifas.cartelas.whatsapp-vendedor', [$other, $ana]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_view_only_user_cannot_distribute_add_numbers_or_send_whatsapp(): void
    {
        $user = User::create(['name' => 'Leitor', 'email' => 'viewer@example.test', 'password' => Hash::make('password')]);
        $user->setRelation('permissions', collect([new Permission(['key' => 'rifas.index.view'])]));
        $user->setRelation('member', null);
        $rifa = $this->rifa(); $cartela = $rifa->cartelas()->first();
        $this->actingAs($user)->getJson(route('rifas.cartelas.index', $rifa))->assertOk();
        $this->postJson(route('rifas.cartelas.distribuir', $rifa))->assertForbidden();
        $this->postJson(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 5])->assertForbidden();
        $this->postJson(route('rifas.cartelas.whatsapp', [$rifa, $cartela]))->assertForbidden();
        $this->getJson(route('rifas.cartelas.destinatarios', $rifa))->assertForbidden();
        $member = $this->member(null, 'Destinatário');
        $this->postJson(route('rifas.cartelas.whatsapp-vendedor', [$rifa, $member]))->assertForbidden();
        $this->getJson(route('rifas.configuracao.edit'))->assertForbidden();
        $this->putJson(route('rifas.configuracao.update'), ['template' => 'Não autorizado'])->assertForbidden();
        $this->assertSame(23, $rifa->numeros()->count());
    }

    public function test_non_admin_manager_can_distribute_cards(): void
    {
        $user = User::create(['name' => 'Gestor', 'email' => 'manager@example.test', 'password' => Hash::make('password')]);
        $user->setRelation('permissions', collect([new Permission(['key' => 'rifas.index.manage'])]));
        $user->setRelation('member', null);
        $department = $this->department(); $this->member($department, 'Ana'); $rifa = $this->rifa();
        $rifa->update(['department_id' => $department->id]);
        $this->actingAs($user)->post(route('rifas.cartelas.distribuir', $rifa))->assertSessionHas('success');
        $this->assertSame(0, $rifa->cartelas()->whereNull('vendedor_id')->count());
    }

    public function test_new_number_batch_is_assigned_only_to_the_chosen_seller_without_changing_old_cards_or_sales(): void
    {
        $department = $this->department();
        $ana = $this->member($department, 'Ana'); $bia = $this->member($department, 'Bia');
        $rifa = $this->rifa($department);
        $oldCards = $rifa->cartelas()->orderBy('id')->get();
        $oldCards->last()->update(['vendedor_id' => null]);
        $oldNumberId = $rifa->numeros()->max('id');
        $oldCardId = $rifa->cartelas()->max('id');
        app(VendaRifaService::class)->registrarVendaRapida($rifa, [
            'numero_ids' => [$oldCards->first()->numeros()->first()->id], 'vendedor_id' => $ana->id, 'comprador_nome' => 'Comprador',
        ]);
        app(VendaRifaService::class)->registrarVendaRapida($rifa, [
            'numero_ids' => [$oldCards[1]->numeros()->first()->id], 'vendedor_id' => $bia->id, 'comprador_nome' => 'Reserva', 'status' => 'reservado',
        ]);
        $numbersBefore = $rifa->numeros()->orderBy('id')->get()->toJson();
        $cardsBefore = $rifa->cartelas()->orderBy('id')->get()->toJson();
        $salesBefore = DB::table('rifa_vendas')->orderBy('id')->get()->toJson();
        $pivotsBefore = DB::table('cartela_numero')->orderBy('id')->get()->toJson();
        $this->actingAs($this->admin())->post(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 7, 'vendedor_id' => $ana->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success')
            ->assertRedirect(route('rifas.cartelas.index', [$rifa, 'vendedor_id' => $ana->id]));
        $newCards = $rifa->cartelas()->where('id', '>', $oldCardId)->orderBy('id')->withCount('numeros')->get();
        $this->assertSame([$ana->id, $ana->id], $newCards->pluck('vendedor_id')->all());
        $this->assertSame([5, 2], $newCards->pluck('numeros_count')->all());
        $this->assertSame(30, $rifa->fresh()->quantidade_numeros);
        $this->assertSame(['0024','0025','0026','0027','0028','0029','0030'], $rifa->numeros()->where('id', '>', $oldNumberId)->orderBy('id')->pluck('numero')->all());
        $this->assertSame(7, $rifa->numeros()->where('id', '>', $oldNumberId)->where('status', 'disponivel')->whereNull('vendedor_id')->whereNull('venda_id')->count());
        $this->assertSame($numbersBefore, $rifa->numeros()->where('id', '<=', $oldNumberId)->orderBy('id')->get()->toJson());
        $this->assertSame($cardsBefore, $rifa->cartelas()->where('id', '<=', $oldCardId)->orderBy('id')->get()->toJson());
        $this->assertSame($salesBefore, DB::table('rifa_vendas')->orderBy('id')->get()->toJson());
        $this->assertSame($pivotsBefore, DB::table('cartela_numero')->where('cartela_id', '<=', $oldCardId)->orderBy('id')->get()->toJson());
        Http::assertNothingSent();
    }

    public function test_seller_selection_is_available_on_both_pages_and_only_lists_current_active_eligible_members(): void
    {
        $department = $this->department(); $ana = $this->member($department, 'Ana');
        $other = $this->member(null, 'Fora da rifa');
        $rifa = $this->rifa($department);
        $inactive = $this->member($department, 'Inativo', ['status' => 'inativo']);
        $deleted = $this->member($department, 'Excluído'); $deleted->delete();
        $removed = $this->member(null, 'Retirado da distribuição');
        $rifa->cartelas()->first()->update(['vendedor_id' => $removed->id]);
        $this->actingAs($this->admin());
        foreach ([route('rifas.show', $rifa), route('rifas.cartelas.index', $rifa)] as $url) {
            $this->get($url)->assertOk()->assertSee('id="rifa-new-numbers-seller"', false)->assertSee('Vendedor dos novos números')
                ->assertViewHas('vendedoresParaNovosNumeros', fn ($members) => $members->modelKeys() === [$ana->id]);
        }
        foreach ([$other->id, $inactive->id, $deleted->id, $removed->id, 999999, 0, 'abc', [$ana->id]] as $id) {
            $this->postJson(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 5, 'vendedor_id' => $id])
                ->assertUnprocessable()->assertJsonValidationErrors('vendedor_id');
        }
        $this->assertSame(23, $rifa->numeros()->count());
        $this->assertSame(5, $rifa->cartelas()->count());
        $this->assertSame(23, $rifa->fresh()->quantidade_numeros);
    }

    public function test_legacy_rifa_can_assign_a_new_batch_to_an_active_member_without_changing_its_roster(): void
    {
        $ana = $this->member(null, 'Ana');
        $this->member(null, 'Inativo', ['status' => 'inativo']);
        $rifa = $this->rifa();
        $this->actingAs($this->admin())->get(route('rifas.show', $rifa))
            ->assertOk()->assertViewHas('vendedoresParaNovosNumeros', fn ($members) => $members->modelKeys() === [$ana->id]);
        $lastCardId = $rifa->cartelas()->max('id');
        $this->post(route('rifas.numeros.adicionar', $rifa), ['quantidade' => 3, 'vendedor_id' => $ana->id])->assertSessionHasNoErrors();
        $this->assertSame($ana->id, $rifa->cartelas()->where('id', '>', $lastCardId)->sole()->vendedor_id);
        $this->assertSame(5, $rifa->cartelas()->where('id', '<=', $lastCardId)->whereNull('vendedor_id')->count());
        $this->assertSame(0, $rifa->vendedoresSelecionados()->count());
        $this->assertNull($rifa->fresh()->department_id);
        $this->assertSame(0, $rifa->vendas()->count());
    }

    public function test_service_rejects_an_ineligible_seller_without_creating_any_numbers(): void
    {
        $department = $this->department(); $this->member($department, 'Ana');
        $outsider = $this->member(null, 'Outra rifa'); $rifa = $this->rifa($department);
        try {
            app(RifaService::class)->adicionarNumeros($rifa, 5, $outsider->id);
            $this->fail('Deveria recusar um vendedor fora da distribuição da rifa.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('vendedor_id', $exception->errors());
        }
        $this->assertSame(23, $rifa->numeros()->count());
        $this->assertSame(5, $rifa->cartelas()->count());
    }

    public function test_targeted_number_generation_requires_edit_permission_and_an_active_rifa(): void
    {
        $ana = $this->member(null, 'Ana'); $rifa = $this->rifa();
        $user = User::create(['name' => 'Vendedor', 'email' => 'seller-permission@example.test', 'password' => Hash::make('password')]);
        $user->setRelation('permissions', collect([new Permission(['key' => 'rifas.sales.manage']), new Permission(['key' => 'rifas.index.view'])]));
        $user->setRelation('member', null);
        $payload = ['quantidade' => 5, 'vendedor_id' => $ana->id];
        $url = route('rifas.numeros.adicionar', $rifa);
        $this->actingAs($user)->postJson($url, $payload)->assertForbidden();
        $this->get(route('rifas.show', $rifa))->assertOk()->assertDontSee('id="rifa-new-numbers-seller"', false);
        $user->setRelation('permissions', collect([new Permission(['key' => 'rifas.index.edit'])]));
        $this->actingAs($user)->post($url, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(28, $rifa->numeros()->count());
        foreach (['finalizada', 'cancelada'] as $status) {
            $rifa->update(['status' => $status]);
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('quantidade');
        }
        $this->assertSame(28, $rifa->numeros()->count());
        $this->assertSame(6, $rifa->cartelas()->count());
    }
}
