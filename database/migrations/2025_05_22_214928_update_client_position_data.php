<?php

use App\Models\ClientVisitDay;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Tabla directa, no el modelo: Client usa SoftDeletes y en este punto
        // de las migraciones todavía no existe clients.deleted_at.
        DB::table('clients')->get()->each(function ($client) {
            ClientVisitDay::create([
                'client_id' => $client->id,
                'visit_day' => $client->visit_day,
                'position' => $client->position,
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
