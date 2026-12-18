<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * The step-by-step job of completing the inventory, so the assistant follows the same safe
 * order every time. Clients that show MCP prompts offer it as a command (/completar_inventario).
 */
class CompletarInventarioPrompt extends Prompt
{
    protected string $name = 'completar_inventario';

    protected string $title = 'Completar el inventario';

    protected string $description = 'Guía paso a paso para cargar o completar productos, fotos, precios y stock del catálogo.';

    public function arguments(): array
    {
        return [
            new Argument('carpeta_fotos', 'Carpeta de la computadora donde están las fotos de los productos (opcional).', false),
            new Argument('indicaciones', 'Lo que quieres hacer, por ejemplo: "carga los aretes nuevos" o "completa las fotos que faltan" (opcional).', false),
        ];
    }

    public function handle(Request $request): Response
    {
        $carpeta = trim((string) $request->get('carpeta_fotos', ''));
        $indicaciones = trim((string) $request->get('indicaciones', ''));

        return Response::text(implode("\n", array_filter([
            'Vamos a completar el inventario de la tienda de joyería con las herramientas del MCP "catalogo". Trabaja así:',
            '',
            '1. Revisa: usa inventario_revisar para ver qué productos están incompletos y qué les falta. Usa categorias_listar, atributos_listar y valores_listar para conocer los IDs que ya existen.',
            $carpeta !== ''
                ? "2. Fotos: mira las fotos de la carpeta {$carpeta} y agrúpalas por producto. Antes de crear un producto, busca con productos_listar (search) si ya existe, para no duplicarlo."
                : '2. Fotos: pregúntame en qué carpeta están las fotos. Míralas y agrúpalas por producto. Antes de crear un producto, busca con productos_listar (search) si ya existe, para no duplicarlo.',
            '3. Sube las fotos con imagenes_preparar_subida: ejecuta el comando curl que te da, con hasta 10 fotos por envío. Guarda la URL /storage/... de cada foto junto al nombre de su archivo.',
            '4. Producto nuevo: productos_crear con nombre, id_categoria, descripción y sus variantes (precio, stock, valores e imagenes con las URL subidas).',
            '   Producto que ya existe: productos_actualizar o variantes_actualizar. Para sumar fotos usa imagenes_agregar, que no borra las que ya tiene; imagenes reemplaza toda la galería.',
            '5. Nunca inventes precios, stock, medidas ni materiales: si no están en mis indicaciones o en el nombre de la foto, pregúntame y espera mi respuesta. Antes de crear muchos productos, muéstrame una tabla corta (producto, categoría, precio, stock, fotos) y espera mi visto bueno.',
            '6. Si falta una categoría, un color o un valor, créalo con categorias_crear o valores_crear solo después de confirmarlo conmigo.',
            '7. Al terminar, vuelve a usar inventario_revisar y dime qué quedó completo y qué falta, con el enlace de cada producto creado.',
            $indicaciones !== '' ? "\nLo que quiero hacer ahora: {$indicaciones}" : null,
        ], fn ($l) => $l !== null)));
    }
}
