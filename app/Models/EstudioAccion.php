<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A button of the "Estudio IA": visible text plus the saved prompt sent to Gemini. */
class EstudioAccion extends Model
{
    public const TIPOS = ['individual', 'conjunto', 'plantilla'];

    protected $table = 'estudio_acciones';

    protected $fillable = ['titulo', 'descripcion', 'prompt', 'tipo', 'proporcion', 'orden', 'activo'];

    protected $casts = [
        'activo' => 'boolean',
        'orden' => 'integer',
    ];
}
