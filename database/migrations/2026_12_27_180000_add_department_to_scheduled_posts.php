<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('scheduled_posts', 'department_id')) {
            Schema::table('scheduled_posts', function (Blueprint $table) {
                $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            });
        }

        // As publicações anteriores à campanha permanecem na aba padrão de Mídia.
        $youth = DB::table('departments')->where('id', 5)->where('name', 'Jovens')->value('id');
        if (!$youth) {
            return;
        }

        DB::transaction(function () use ($youth) {
            $posts = DB::table('scheduled_posts')->whereNull('department_id')
                ->where('event_name', 'like', 'UPC 2027 • % • 2027-__-__')
                ->lockForUpdate()->get();

            foreach ($posts as $post) {
                $changes = ['department_id' => $youth];
                if ($post->status === 'agendado' && $post->caption !== null) {
                    $caption = preg_replace('/• PGI(?=\r?$)/mu', '• PGI • 19h30', $post->caption);
                    if (str_starts_with($post->event_name, 'UPC 2027 • PGI – Pequenos Grupos • ')) {
                        $caption = str_replace(' • Confirme o horário com a liderança.', ', às 19h30.', $caption);
                    }
                    $changes['caption'] = $caption;
                }
                DB::table('scheduled_posts')->where('id', $post->id)->update($changes);
            }
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_posts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });
    }
};
