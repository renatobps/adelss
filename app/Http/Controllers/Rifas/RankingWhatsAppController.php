<?php

namespace App\Http\Controllers\Rifas;

use App\Http\Controllers\Controller;
use App\Models\Rifa;
use App\Services\RifaRankingService;
use App\Services\WhatsAppService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RankingWhatsAppController extends Controller
{
    public function create(Rifa $rifa, WhatsAppService $whatsapp, RifaRankingService $service): View
    {
        $this->authorize('update', $rifa);
        $ranking = $service->top5($rifa);
        $mensagem = $service->mensagem($rifa, $ranking);
        $instances = collect($whatsapp->listInstances())
            ->filter(fn (array $instance): bool => filled($instance['id'] ?? null)
                && !empty($instance['connected']) && filled($instance['token'] ?? null))
            ->map(fn (array $instance): array => ['id' => $instance['id'], 'name' => $instance['name']]);

        return view('rifas.ranking-whatsapp', compact('rifa', 'ranking', 'mensagem', 'instances'));
    }

    public function groups(Request $request, Rifa $rifa, WhatsAppService $whatsapp): JsonResponse
    {
        $this->authorize('update', $rifa);
        $data = $request->validate(['instance_id' => ['required', 'string', 'max:128']]);
        $result = $whatsapp->listGroupsNaInstancia($data['instance_id']);

        return response()->json(($result['success'] ?? false)
            ? ['groups' => $result['groups'] ?? []]
            : ['message' => $result['error'] ?? 'Não foi possível carregar os grupos.'], ($result['success'] ?? false) ? 200 : 422)
            ->header('Cache-Control', 'no-store, private');
    }

    public function send(Request $request, Rifa $rifa, WhatsAppService $whatsapp, RifaRankingService $service): JsonResponse
    {
        $this->authorize('update', $rifa);
        $data = $request->validate([
            'instance_id' => ['required', 'string', 'max:128'],
            'group_jid' => ['required', 'string', 'max:128', 'regex:/^[0-9]+(?:-[0-9]+)?@g\.us$/'],
            'preview_hash' => ['required', 'string', 'size:64'],
        ]);
        $ranking = $service->top5($rifa);
        if ($ranking->isEmpty()) {
            return response()->json(['message' => 'Esta rifa ainda não tem vendas com vendedor identificado para gerar o ranking.'], 422);
        }
        $mensagem = $service->mensagem($rifa, $ranking);
        if (!hash_equals(hash('sha256', $mensagem), $data['preview_hash'])) {
            return response()->json(['message' => 'O ranking mudou. Atualize a página para conferir a nova prévia antes de enviar.'], 422);
        }

        // Confere novamente o destino na conta selecionada, sem confiar no nome do grupo ou no navegador.
        $result = $whatsapp->listGroupsNaInstancia($data['instance_id']);
        if (!($result['success'] ?? false)) {
            return response()->json(['message' => $result['error'] ?? 'Não foi possível confirmar o grupo.'], 422);
        }
        if (!collect($result['groups'] ?? [])->contains('jid', $data['group_jid'])) {
            return response()->json(['message' => 'O grupo não está disponível na instância selecionada. Carregue os grupos novamente.'], 422);
        }

        try {
            $envio = $whatsapp->enviarMensagemNaInstancia($data['instance_id'], $data['group_jid'], $mensagem, 'rifa_ranking');
        } catch (ConnectionException) {
            return response()->json(['message' => 'O WhatsApp não confirmou o envio. Confira o histórico e o grupo antes de repetir.'], 502);
        }
        if (!($envio['success'] ?? false)) {
            return response()->json(['message' => $envio['error'] ?? 'O WhatsApp não confirmou o envio.'], 422);
        }

        return response()->json(['success' => true, 'message' => 'Top 5 enviado ao grupo com sucesso!']);
    }
}
