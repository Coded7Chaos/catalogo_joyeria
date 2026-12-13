<?php

namespace App\Http\Controllers;

use App\Models\Ajuste;
use App\Models\EstudioAccion;
use App\Services\GeminiImagenes;
use App\Support\ImagenOptimizada;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use RuntimeException;

/**
 * "Estudio IA": upload photos, press a button and Gemini creates catalogue images with
 * the button's saved prompt. Results are kept in storage/app/public/estudio.
 */
class EstudioController extends Controller
{
    private const CARPETA = 'estudio';

    private const MAX_FOTOS = 6;

    public function index()
    {
        return Inertia::render('Admin/Estudio', [
            'acciones' => EstudioAccion::where('activo', true)->orderBy('orden')->orderBy('id')
                ->get(['id', 'titulo', 'descripcion', 'tipo']),
            'generadas' => $this->generadas(),
            'configurado' => (bool) GeminiImagenes::clave(),
            'maxFotos' => self::MAX_FOTOS,
        ]);
    }

    public function generar(Request $request, GeminiImagenes $gemini)
    {
        $accion = EstudioAccion::where('activo', true)->findOrFail($request->input('accion_id'));
        $esPlantilla = $accion->tipo === 'plantilla';
        $max = $accion->tipo === 'individual' ? 1 : self::MAX_FOTOS - ($esPlantilla ? 1 : 0);

        $request->validate([
            'imagenes' => ['required', 'array', 'min:1', 'max:'.$max],
            'imagenes.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            'plantilla' => [Rule::requiredIf($esPlantilla), 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
        ], [
            'plantilla.required' => 'Sube la imagen plantilla.',
            'imagenes.required' => 'Sube al menos una foto.',
            'imagenes.max' => 'Puedes subir hasta :max fotos para este botón.',
        ]);

        $partes = [];
        if ($esPlantilla) {
            $partes[] = ['texto' => 'Imagen PLANTILLA (copia su composición y estilo):'];
            $partes[] = $this->imagen($request->file('plantilla'));
        }
        foreach (array_values($request->file('imagenes')) as $i => $foto) {
            if ($esPlantilla || count($request->file('imagenes')) > 1) {
                $partes[] = ['texto' => 'Imagen de PRODUCTO REAL '.($i + 1).':'];
            }
            $partes[] = $this->imagen($foto);
        }
        $partes[] = ['texto' => $accion->prompt];

        @set_time_limit(200);

        try {
            $resultado = $gemini->generar($partes, $accion->proporcion);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $extension = match ($resultado['mime']) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };
        $nombre = now()->format('Ymd-His').'-'.Str::slug($accion->titulo).'-'.Str::lower(Str::random(6)).'.'.$extension;
        Storage::disk('public')->put(self::CARPETA.'/'.$nombre, $resultado['bytes']);

        return response()->json([
            'imagen' => $this->datosImagen($nombre),
            'texto' => $resultado['texto'],
        ]);
    }

    public function eliminar(string $nombre)
    {
        abort_unless(preg_match('/^[A-Za-z0-9._-]+$/', $nombre) && ! str_contains($nombre, '..'), 404);
        Storage::disk('public')->delete(self::CARPETA.'/'.$nombre);

        return response()->json(['ok' => true]);
    }

    // ── Botones y ajustes ──

    public function acciones()
    {
        $clave = GeminiImagenes::clave();

        return Inertia::render('Admin/EstudioAcciones', [
            'acciones' => EstudioAccion::orderBy('orden')->orderBy('id')->get(),
            'ajustes' => [
                'origenClave' => GeminiImagenes::origenClave(),
                'claveTermina' => $clave ? substr($clave, -4) : null,
                'modelo' => Ajuste::get('gemini_modelo', ''),
                'modeloPorDefecto' => config('services.gemini.modelo'),
            ],
            'proporciones' => GeminiImagenes::PROPORCIONES,
        ]);
    }

    private function reglasAccion(): array
    {
        return [
            'titulo' => 'required|string|max:60',
            'descripcion' => 'nullable|string|max:200',
            'prompt' => 'required|string|max:8000',
            'tipo' => ['required', Rule::in(EstudioAccion::TIPOS)],
            'proporcion' => ['nullable', Rule::in(GeminiImagenes::PROPORCIONES)],
            'orden' => 'nullable|integer|min:0|max:9999',
            'activo' => 'boolean',
        ];
    }

    public function accionStore(Request $request)
    {
        $datos = $request->validate($this->reglasAccion());
        $datos['orden'] ??= (int) EstudioAccion::max('orden') + 1;
        EstudioAccion::create($datos);

        return back()->with('status', 'Botón creado.');
    }

    public function accionUpdate(Request $request, string $id)
    {
        $datos = $request->validate($this->reglasAccion());
        $datos['orden'] ??= 0;
        EstudioAccion::findOrFail($id)->update($datos);

        return back()->with('status', 'Botón guardado.');
    }

    public function accionDestroy(string $id)
    {
        EstudioAccion::findOrFail($id)->delete();

        return back()->with('status', 'Botón eliminado.');
    }

    public function ajustesUpdate(Request $request)
    {
        $request->validate([
            'clave' => 'nullable|string|max:200',
            'borrar_clave' => 'boolean',
            'modelo' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/'],
        ], ['modelo.regex' => 'Escribe solo el nombre del modelo, por ejemplo gemini-2.5-flash-image.']);

        $valores = ['gemini_modelo' => $request->input('modelo')];
        if ($request->boolean('borrar_clave')) {
            $valores['gemini_api_key'] = null;
        } elseif (filled($clave = trim((string) $request->input('clave')))) {
            $valores['gemini_api_key'] = Crypt::encryptString($clave);
        }
        Ajuste::guardar($valores);

        return back()->with('status', 'Ajustes de Gemini guardados.');
    }

    public function probar(GeminiImagenes $gemini)
    {
        try {
            $modelos = $gemini->modelosDeImagen();
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 502);
        }

        $modelo = GeminiImagenes::modelo();

        return response()->json([
            'ok' => true,
            'modelos' => $modelos,
            'modelo' => $modelo,
            'modeloDisponible' => in_array($modelo, $modelos, true),
        ]);
    }

    // ── Helpers ──

    /** Image piece for Gemini; big photos are shrunk first so the request stays light. */
    private function imagen(UploadedFile $archivo): array
    {
        $ruta = $archivo->getRealPath();
        $info = @getimagesize($ruta);
        $grande = $archivo->getSize() > 4 * 1024 * 1024 || ($info && max($info[0], $info[1]) > 2048);

        if ($grande && ($webp = ImagenOptimizada::webp($ruta, 2048, 90))) {
            $temporal = tempnam(sys_get_temp_dir(), 'estudio');
            file_put_contents($temporal, $webp);
            register_shutdown_function(fn () => @unlink($temporal));

            return ['ruta' => $temporal, 'mime' => 'image/webp'];
        }

        return ['ruta' => $ruta, 'mime' => $info['mime'] ?? $archivo->getMimeType()];
    }

    private function generadas(): array
    {
        $disco = Storage::disk('public');

        return collect($disco->files(self::CARPETA))
            ->filter(fn ($f) => preg_match('/\.(png|jpe?g|webp)$/i', $f))
            ->sortByDesc(fn ($f) => $disco->lastModified($f))
            ->take(60)
            ->map(fn ($f) => $this->datosImagen(basename($f)))
            ->values()
            ->all();
    }

    private function datosImagen(string $nombre): array
    {
        return [
            'nombre' => $nombre,
            'url' => '/storage/'.self::CARPETA.'/'.$nombre,
        ];
    }
}
