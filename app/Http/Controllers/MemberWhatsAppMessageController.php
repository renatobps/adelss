<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Member;
use App\Models\Rifa;
use App\Services\WhatsAppService;
use App\Services\MemberWhatsAppMessageTemplateService;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberWhatsAppMessageController extends Controller
{
    public function __construct(private MemberWhatsAppMessageTemplateService $templates) {}

    public function create(Department $department, WhatsAppService $whatsapp): View
    {
        $this->authorize('update', $department);

        return $this->form($department->members(), $whatsapp, [
            'titulo' => 'Enviar WhatsApp aos membros',
            'nome' => $department->name,
            'voltar' => route('departments.show', $department),
            'lista' => route('departments.index'),
            'modulo' => 'Departamentos',
            'enviar' => route('departments.members-message.send', $department),
            'variaveis' => $this->templates->variaveis($department),
        ]);
    }

    public function send(Request $request, Department $department, WhatsAppService $whatsapp): JsonResponse
    {
        $this->authorize('update', $department);

        return $this->entregar($request, $department->members(), $whatsapp, 'department_message', $department);
    }

    public function createForRifa(Rifa $rifa, WhatsAppService $whatsapp): View
    {
        $this->authorize('update', $rifa);

        return $this->form($this->vendedoresDaRifa($rifa), $whatsapp, [
            'titulo' => 'Enviar WhatsApp aos vendedores',
            'nome' => $rifa->nome,
            'voltar' => route('rifas.show', $rifa),
            'lista' => route('rifas.index'),
            'modulo' => 'Rifas',
            'enviar' => route('rifas.sellers-message.send', $rifa),
            'variaveis' => $this->templates->variaveis($rifa),
        ]);
    }

    public function sendForRifa(Request $request, Rifa $rifa, WhatsAppService $whatsapp): JsonResponse
    {
        $this->authorize('update', $rifa);

        return $this->entregar($request, $this->vendedoresDaRifa($rifa), $whatsapp, 'rifa_message', $rifa);
    }

    private function vendedoresDaRifa(Rifa $rifa): Builder
    {
        return Member::query()->where(fn (Builder $query) => $query
            ->whereIn('members.id', $rifa->vendedoresSelecionados()->select('members.id'))
            ->orWhereIn('members.id', $rifa->cartelas()->whereNotNull('vendedor_id')->select('vendedor_id')));
    }

    private function form(Builder|Relation $query, WhatsAppService $whatsapp, array $pagina): View
    {
        $members = $query->orderBy('members.name')->get(['members.id', 'members.name', 'members.phone'])
            ->unique('id')->map(fn (Member $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'hasPhone' => $this->telefoneValido((string) $member->phone),
            ]);

        $instances = collect($whatsapp->listInstances())
            ->filter(fn (array $instance): bool => filled($instance['id'] ?? null)
                && !empty($instance['connected']) && filled($instance['token'] ?? null))
            ->map(fn (array $instance): array => ['id' => $instance['id'], 'name' => $instance['name']]);

        return view('shared.whatsapp-members-message', compact('pagina', 'members', 'instances'));
    }

    private function entregar(Request $request, Builder|Relation $query, WhatsAppService $whatsapp, string $tipo, Department|Rifa $contexto): JsonResponse
    {
        $dados = $request->validate([
            'member_id' => ['required', 'integer'],
            'instance_id' => ['required', 'string', 'max:128'],
            'message' => ['required', 'string', 'max:4000'],
        ]);

        $member = $query->where('members.id', $dados['member_id'])->firstOrFail();
        $telefone = (string) $member->phone;
        if (! $this->telefoneValido($telefone)) {
            return response()->json(['message' => 'O destinatário não tem um número de WhatsApp válido.'], 422);
        }
        $mensagem = $this->templates->gerar($dados['message'], $member, $contexto);

        try {
            $resultado = $whatsapp->enviarMensagemNaInstancia($dados['instance_id'], $telefone, $mensagem, $tipo);
        } catch (ConnectionException) {
            return response()->json(['message' => 'O WhatsApp não confirmou o envio. Confira o histórico antes de repetir.'], 502);
        }

        if (! ($resultado['success'] ?? false)) {
            return response()->json(['message' => $resultado['error'] ?? 'O WhatsApp não confirmou o envio.'], 422);
        }

        return response()->json(['success' => true]);
    }

    private function telefoneValido(string $telefone): bool
    {
        return preg_match('/^55[1-9][0-9]{9,10}$/', WhatsAppService::normalizarNumero($telefone)) === 1;
    }
}
