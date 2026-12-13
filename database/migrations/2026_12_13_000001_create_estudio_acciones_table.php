<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Botones del "Estudio IA": cada uno tiene un texto visible y un prompt guardado que se
 * envía a Gemini junto con las fotos. Se crean con tres botones de ejemplo, editables
 * desde /admin/estudio/botones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estudio_acciones', function (Blueprint $table) {
            $table->id();
            $table->string('titulo', 60);
            $table->string('descripcion', 200)->nullable();
            $table->text('prompt');
            // individual: cada foto da su propia imagen · conjunto: todas las fotos dan una imagen
            // plantilla: una foto plantilla + fotos reales dan una imagen
            $table->string('tipo', 20)->default('individual');
            // Proporción de la imagen generada ("1:1", "4:5"…); vacío = la que elija Gemini.
            $table->string('proporcion', 10)->nullable();
            $table->unsignedInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        $ahora = now();
        DB::table('estudio_acciones')->insert([
            [
                'titulo' => 'Fondo blanco',
                'descripcion' => 'Pone cada joya sobre un fondo blanco limpio de catálogo.',
                'tipo' => 'individual',
                'proporcion' => '1:1',
                'orden' => 1,
                'prompt' => "Edita esta fotografía de producto de joyería para un catálogo profesional. Reemplaza todo el fondo por un fondo blanco puro y uniforme (#FFFFFF), sin texturas ni degradados.\n\nConserva la joya exactamente igual: misma forma, proporciones, colores, metal, piedras, brillo, reflejos y detalles. No agregues, quites ni cambies ningún elemento del producto.\n\nCentra el producto con un margen cómodo alrededor y agrega solo una sombra suave y natural debajo para que no parezca flotando. Iluminación de estudio limpia, nítida y realista. No agregues texto, logos ni marcas de agua.",
            ],
            [
                'titulo' => 'Dentro de otra imagen',
                'descripcion' => 'Copia el estilo de una foto plantilla, pero con tus productos reales.',
                'tipo' => 'plantilla',
                'proporcion' => null,
                'orden' => 2,
                'prompt' => "Crea una nueva fotografía de catálogo que se vea casi idéntica a la imagen PLANTILLA: misma composición, encuadre, ángulo de cámara, fondo, superficie, utilería, iluminación, paleta de colores y estilo.\n\nReemplaza los productos que aparecen en la plantilla por los productos de las imágenes de PRODUCTO REAL, colocándolos en la misma posición y a la misma escala que ocupan los productos en la plantilla.\n\nLos productos reales deben verse exactamente como en sus fotos: misma forma, color, metal, piedras, cantidad y detalles. No los inventes, no los modifiques y no los mezcles con los productos de la plantilla. Integra sombras y reflejos de forma realista. No agregues texto, logos ni marcas de agua.",
            ],
            [
                'titulo' => 'Juntar en una foto',
                'descripcion' => 'Reúne varias joyas en una sola foto de catálogo.',
                'tipo' => 'conjunto',
                'proporcion' => '1:1',
                'orden' => 3,
                'prompt' => "Crea una sola fotografía de catálogo de joyería que muestre juntos todos los productos de las imágenes, ordenados de forma armoniosa y elegante sobre un fondo claro y neutro, con iluminación suave de estudio.\n\nCada producto debe verse exactamente como en su foto: misma forma, color, metal, piedras y detalles. No agregues productos que no estén en las imágenes ni cambies los existentes. No agregues texto, logos ni marcas de agua.",
            ],
        ]);

        DB::table('estudio_acciones')->update(['created_at' => $ahora, 'updated_at' => $ahora]);
    }

    public function down(): void
    {
        Schema::dropIfExists('estudio_acciones');
    }
};
