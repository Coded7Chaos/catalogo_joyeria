import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import WhatsappLayout, { boton, input, tarjeta } from '@/Components/Admin/Whatsapp';

function Campo({ form, clave, etiqueta, ayuda, filas = 3, tipo, paso = '0.01' }) {
    return (
        <div>
            <label className="mb-1.5 block text-sm font-medium text-joya-black">{etiqueta}</label>
            {tipo ? (
                <input type={tipo} step={paso} min="0" value={form.data[clave]} onChange={(e) => form.setData(clave, e.target.value)} className={input} />
            ) : (
                <textarea rows={filas} value={form.data[clave]} onChange={(e) => form.setData(clave, e.target.value)} className={input} />
            )}
            {ayuda && <p className="mt-1 text-[11px] text-joya-gray">{ayuda}</p>}
            {form.errors[clave] && <p className="mt-1 text-xs text-red-500">{form.errors[clave]}</p>}
        </div>
    );
}

function Estado({ ok, nombre }) {
    return (
        <li className="flex items-center justify-between gap-2 py-1.5 text-sm">
            <code className="text-xs">{nombre}</code>
            <span className={ok ? 'text-emerald-600' : 'text-amber-700'}>{ok ? 'Listo' : 'Falta'}</span>
        </li>
    );
}

const DIAS = [
    ['1', 'Lun'],
    ['2', 'Mar'],
    ['3', 'Mié'],
    ['4', 'Jue'],
    ['5', 'Vie'],
    ['6', 'Sáb'],
    ['7', 'Dom'],
];

function Interruptor({ form, clave, etiqueta, ayuda }) {
    const activo = form.data[clave] === '1';
    return (
        <label className="flex cursor-pointer items-start justify-between gap-4">
            <span>
                <span className="block text-sm font-medium text-joya-black">{etiqueta}</span>
                {ayuda && <span className="mt-0.5 block text-[11px] text-joya-gray">{ayuda}</span>}
            </span>
            <input type="checkbox" className="mt-1 h-4 w-4 accent-vino" checked={activo} onChange={(e) => form.setData(clave, e.target.checked ? '1' : '0')} />
        </label>
    );
}

function ModeloQueResponde({ form, configuracion }) {
    const { errors } = usePage().props;
    const [probando, setProbando] = useState(false);
    const probar = () =>
        router.post('/admin/whatsapp/modelo-local/probar', {}, { preserveScroll: true, onStart: () => setProbando(true), onFinish: () => setProbando(false) });
    const opciones = [
        { clave: 'claude', titulo: 'Claude', detalle: `${configuracion.modelo}, por la API de Anthropic. El más capaz; cuesta centavos por mensaje.` },
        { clave: 'local', titulo: 'Modelo local', detalle: `${form.data.chatbot_local_modelo || 'gemma4:e4b'} en tu computadora, por el túnel de Cloudflare. Gratis, más lento y menos capaz.` },
    ];

    return (
        <div className="space-y-3 rounded-lg border border-joya-border bg-white p-4">
            <div className="text-sm font-medium text-joya-black">Modelo que responde</div>
            <div className="grid gap-2 sm:grid-cols-2">
                {opciones.map((o) => (
                    <label
                        key={o.clave}
                        className={`cursor-pointer rounded-lg border p-3 ${form.data.chatbot_proveedor === o.clave ? 'border-vino bg-vino/5' : 'border-joya-border'}`}
                    >
                        <span className="flex items-center gap-2 text-sm font-medium text-tinta">
                            <input type="radio" className="accent-vino" checked={form.data.chatbot_proveedor === o.clave} onChange={() => form.setData('chatbot_proveedor', o.clave)} />
                            {o.titulo}
                        </span>
                        <span className="mt-1 block text-[11px] text-joya-gray">{o.detalle}</span>
                    </label>
                ))}
            </div>
            <Interruptor
                form={form}
                clave="chatbot_respaldo"
                etiqueta="Si el modelo elegido falla, que responda el otro"
                ayuda="Por ejemplo, si la API de Claude no funciona o tu computadora está apagada. Si los dos fallan, el chat pasa a una persona."
            />
            <Campo
                form={form}
                clave="chatbot_local_modelo"
                etiqueta="Modelo local (nombre en Ollama)"
                tipo="text"
                ayuda="gemma4:e4b para 16 GB de RAM; gemma4:e2b si la computadora tiene 12 GB o va muy lenta. Guarda antes de probar."
            />
            <div className="flex flex-wrap items-center gap-3">
                <button type="button" onClick={probar} disabled={probando || !configuracion.local_url} className="rounded-full border border-joya-border px-4 py-2 text-sm text-tinta hover:border-vino hover:text-vino disabled:opacity-50">
                    {probando ? 'Probando… (puede tardar un minuto)' : 'Probar modelo local'}
                </button>
                {!configuracion.local_url && <span className="text-[11px] text-joya-gray">Falta CHATBOT_LOCAL_URL en el .env: sigue la guía de docs/MODELO_LOCAL.md.</span>}
            </div>
            {errors.modelo_local && <p className="text-xs text-red-600">{errors.modelo_local}</p>}
        </div>
    );
}

function ControlDelBot({ form, zona, configuracion }) {
    const dias = (form.data.chatbot_horario_dias || '').split(',').filter(Boolean);
    const cambiarDia = (d) => {
        const nuevos = dias.includes(d) ? dias.filter((x) => x !== d) : [...dias, d];
        form.setData('chatbot_horario_dias', nuevos.sort().join(','));
    };

    return (
        <div className="space-y-4 rounded-xl border border-joya-border bg-humo/50 p-5">
            <div>
                <h2 className="text-lg font-medium text-tinta">Control del bot</h2>
                <p className="mt-0.5 text-xs text-joya-gray">Qué modelo responde, cuándo y cuánto. Los mensajes siempre se guardan, aunque el bot no responda.</p>
            </div>
            <ModeloQueResponde form={form} configuracion={configuracion} />
            <Interruptor form={form} clave="chatbot_respuestas_activas" etiqueta="Respuestas del bot encendidas" ayuda="Apagado: el bot no responde ningún chat (no se gasta nada)." />
            <Interruptor
                form={form}
                clave="chatbot_leer_imagenes"
                etiqueta="El bot lee las capturas"
                ayuda="Claude ve las últimas capturas del cliente y busca «mio» y el precio. Cuesta poco: cerca de 1 a 3 dólares por cada 1.000 capturas. Solo funciona con Claude, no con el modelo local."
            />
            <Interruptor
                form={form}
                clave="chatbot_leer_comprobantes"
                etiqueta="El bot lee los comprobantes y sigue con la venta"
                ayuda="Claude mira el comprobante: si el monto es lo que falta pagar y la fecha es de hoy o ayer, le pide al cliente el punto de entrega sin esperar. Si algo no cuadra, te pasa el chat. Igual tú verificas el pago en el banco y lo marcas como pagado. Apagado: el bot no ve los comprobantes y solo dice que el equipo los revisa."
            />
            <Interruptor
                form={form}
                clave="chatbot_requiere_aprobacion"
                etiqueta="Aprobar cada chat nuevo antes de que responda"
                ayuda="Un número que escribe por primera vez queda 'Por aprobar' hasta que presiones 'Aprobar y que responda el bot'."
            />
            {form.data.chatbot_requiere_aprobacion === '1' && (
                <Interruptor
                    form={form}
                    clave="chatbot_aprobar_live"
                    etiqueta="Aprobar solos los chats del live"
                    ayuda="Si el cliente escribe 'mio' (como 'mio 20'), el chat se aprueba solo y el bot responde. Los demás chats nuevos esperan tu aprobación."
                />
            )}
            <Interruptor form={form} clave="chatbot_horario_activo" etiqueta="Responder solo en un horario" ayuda={`Fuera de horario el bot no responde solo. Hora de ${zona}.`} />
            {form.data.chatbot_horario_activo === '1' && (
                <div className="space-y-3 pl-1">
                    <div className="flex flex-wrap gap-1.5">
                        {DIAS.map(([d, nombre]) => (
                            <button
                                key={d}
                                type="button"
                                onClick={() => cambiarDia(d)}
                                className={`rounded-full border px-3 py-1 text-xs ${dias.includes(d) ? 'border-vino bg-vino text-white' : 'border-joya-border text-joya-gray'}`}
                            >
                                {nombre}
                            </button>
                        ))}
                    </div>
                    <div className="flex items-center gap-2 text-sm">
                        <span>De</span>
                        <input type="time" value={form.data.chatbot_horario_desde} onChange={(e) => form.setData('chatbot_horario_desde', e.target.value)} className={`${input} w-32`} />
                        <span>a</span>
                        <input type="time" value={form.data.chatbot_horario_hasta} onChange={(e) => form.setData('chatbot_horario_hasta', e.target.value)} className={`${input} w-32`} />
                    </div>
                    {form.errors.chatbot_horario_desde && <p className="text-xs text-red-500">Revisa la hora de inicio.</p>}
                    {form.errors.chatbot_horario_hasta && <p className="text-xs text-red-500">Revisa la hora de fin.</p>}
                </div>
            )}
            <Campo
                form={form}
                clave="chatbot_espera_segundos" paso="1"
                etiqueta="Esperar antes de responder (segundos)"
                tipo="number"
                ayuda="El bot espera a que el cliente termine de escribir, contando desde su último mensaje, y responde todo junto. Entre 15 y 40 se siente natural."
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <Campo
                    form={form}
                    clave="chatbot_precio_minimo" paso="1"
                    etiqueta="Precio mínimo normal por producto (Bs)"
                    tipo="number"
                    ayuda="Si escribe menos (por ejemplo «mio 2» en vez de 20), el bot no envía el QR y pasa el chat a una persona. 0 = sin mínimo."
                />
                <Campo
                    form={form}
                    clave="chatbot_precio_maximo" paso="1"
                    etiqueta="Precio máximo normal por producto (Bs)"
                    tipo="number"
                    ayuda="Si escribe un precio más alto, 0 o que no se entiende, el bot no envía el QR y pasa el chat a una persona. 0 = sin máximo."
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <Campo form={form} clave="chatbot_max_respuestas_chat_dia" paso="1" etiqueta="Máximo de respuestas por chat al día" tipo="number" ayuda="Al llegar, el chat pasa a una persona. 0 = sin límite." />
                <Campo form={form} clave="chatbot_max_respuestas_dia" paso="1" etiqueta="Máximo de respuestas al día (todos los chats)" tipo="number" ayuda="Al llegar, el bot deja de responder hasta mañana. 0 = sin límite." />
            </div>
        </div>
    );
}

function numero(n) {
    return Number(n || 0).toLocaleString('es-BO');
}

function Consumo({ uso }) {
    const fila = (titulo, d) => (
        <div className="rounded-lg bg-humo px-3 py-2.5">
            <div className="text-[11px] uppercase tracking-wider text-joya-gray">{titulo}</div>
            <div className="mt-0.5 text-lg font-medium text-tinta">{d.costo === null ? '—' : `US$ ${Number(d.costo).toFixed(d.costo < 1 ? 4 : 2)}`}</div>
            <div className="text-[11px] text-joya-gray">
                {numero(d.respuestas)} respuestas · {numero(d.llamadas)} llamadas a Claude
                {d.llamadas_local > 0 && <> · {numero(d.llamadas_local)} al modelo local (gratis)</>}
            </div>
            <div className="text-[11px] text-joya-gray">
                {numero(d.tokens_entrada)} tokens de entrada · {numero(d.tokens_salida)} de salida · {numero(d.tokens_cache_lectura)} leídos del caché
            </div>
        </div>
    );

    return (
        <div className={`${tarjeta} p-6`}>
            <h2 className="text-lg font-medium text-tinta">Consumo de la API de Claude</h2>
            <p className="mt-1 text-xs text-joya-gray">
                Estimado con los precios de <code>{uso.modelo}</code>. El monto real lo cobra Anthropic en console.anthropic.com.
            </p>
            <div className="mt-3 grid gap-2">
                {fila('Hoy', uso.hoy)}
                {fila('Este mes', uso.mes)}
            </div>
        </div>
    );
}

export default function Ajustes({ ajustes, uso, zona, webhook, configuracion, moneda }) {
    const form = useForm(ajustes);
    const [copiado, setCopiado] = useState(false);

    return (
        <WhatsappLayout activa="ajustes" titulo="Información del bot" descripcion="Cómo responde el bot y lo que sabe de la tienda. Si algo no está aquí, el bot no lo inventa y pasa el chat a una persona.">
            <div className="grid gap-6 lg:grid-cols-[1fr_360px]">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put('/admin/whatsapp/ajustes', { preserveScroll: true });
                    }}
                    className={`${tarjeta} space-y-5 p-6`}
                >
                    <ControlDelBot form={form} zona={zona} configuracion={configuracion} />
                    <h2 className="pt-2 text-lg font-medium text-tinta">Información de la tienda</h2>
                    <Campo form={form} clave="chatbot_nombre_tienda" etiqueta="Nombre de la tienda" filas={1} />
                    <Campo form={form} clave="chatbot_presentacion" etiqueta="Sobre la tienda" ayuda="Qué venden, de qué materiales, qué los hace distintos." />
                    <Campo form={form} clave="chatbot_horario" etiqueta="Horario, dirección y contacto" />
                    <Campo
                        form={form}
                        clave="chatbot_recojo"
                        etiqueta="Puntos de entrega"
                        filas={6}
                        ayuda="Dónde puede recibir el cliente su pedido: cada lugar con su dirección o referencia, días y horarios, costo, y cómo se entrega (por ejemplo, si le envían un código o una foto del lugar). El bot da esta información después del comprobante."
                    />
                    <Campo form={form} clave="chatbot_envios" etiqueta="Envíos a otras ciudades o delivery" ayuda="Opcional. A dónde, por qué medio, cuánto cuesta y cuánto tarda." />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Campo form={form} clave="chatbot_costo_envio" etiqueta={`Costo de envío (${moneda})`} tipo="number" />
                        <Campo form={form} clave="chatbot_envio_gratis_desde" etiqueta={`Envío gratis desde (${moneda})`} tipo="number" ayuda="Déjalo vacío si nunca es gratis." />
                    </div>
                    <Campo form={form} clave="chatbot_politicas" etiqueta="Cambios, devoluciones y garantía" />
                    <Campo form={form} clave="chatbot_preguntas" etiqueta="Preguntas frecuentes" filas={6} ayuda="Una pregunta y su respuesta por párrafo: cuidado de las joyas, tallas, grabados, empaque de regalo…" />
                    <Campo form={form} clave="chatbot_instrucciones" etiqueta="Indicaciones para el bot" ayuda="Por ejemplo: ofrecer siempre la caja de regalo, o no prometer entregas el mismo día." />
                    <Campo
                        form={form}
                        clave="chatbot_mensaje_qr"
                        etiqueta="Mensaje al enviar el QR"
                        filas={5}
                        ayuda="Va como texto de la foto del QR, en un solo mensaje. El bot lo adapta: saludo según la hora, total y productos."
                    />
                    <Campo form={form} clave="chatbot_mensaje_traspaso" etiqueta="Qué decir al pasar el chat a una persona" filas={2} ayuda="Opcional. Ejemplo: Te paso con Mila, ella te escribe en unos minutos." />
                    <div className="space-y-3 rounded-xl border border-joya-border p-4">
                        <Interruptor
                            form={form}
                            clave="chatbot_aviso_ventana"
                            etiqueta="Avisar antes de que se cierre la ventana de 24 horas"
                            ayuda="WhatsApp solo deja escribirle a un cliente hasta 24 horas después de su último mensaje. Si un pedido pagado todavía no se marcó como entregado, unas 4 horas antes de que se cierre le enviamos este mensaje (entre 8:00 y 21:00, como máximo 2 veces por pedido). Cuando responde, tenemos 24 horas más. Es gratis."
                        />
                        {form.data.chatbot_aviso_ventana === '1' && (
                            <Campo
                                form={form}
                                clave="chatbot_mensaje_aviso_ventana"
                                etiqueta="Mensaje del aviso"
                                filas={3}
                                ayuda="Termínalo con una pregunta, para que el cliente responda. {pedido} = número del pedido. {confirmacion} = le pide confirmar su punto de entrega y su nombre, o se los pregunta si todavía no los dio. También: {nombre} y {punto}."
                            />
                        )}
                    </div>
                    <Campo form={form} clave="chatbot_mensaje_pago_confirmado" etiqueta="Mensaje cuando verificas un pago" filas={3} ayuda="Al presionar Pago verificado (si marcas «Avisarle»), el bot lo usa como base: lee el chat y no repite lo que ya se dijo, y si falta el punto de entrega le muestra los puntos y le pide su nombre. {pedido} = número del pedido. {entrega} = confirma su punto y nombre, o le pregunta dónde recoger con la lista de puntos. {puntos} = la lista de puntos de entrega. También: {nombre} y {punto}." />
                    <button disabled={form.processing} className={boton}>
                        Guardar
                    </button>
                </form>

                <aside className="space-y-6 self-start">
                    <Consumo uso={uso} />
                    <div className={`${tarjeta} p-6`}>
                        <h2 className="text-lg font-medium text-tinta">URL del webhook</h2>
                        <p className="mt-1 text-xs text-joya-gray">Pégala en Meta for Developers, en tu app, WhatsApp, Configuración, Webhook. Suscríbete al campo messages.</p>
                        <div className="mt-3 flex gap-2">
                            <input readOnly value={webhook} className={`${input} text-xs`} onFocus={(e) => e.target.select()} />
                            <button
                                type="button"
                                onClick={() => {
                                    navigator.clipboard?.writeText(webhook);
                                    setCopiado(true);
                                    setTimeout(() => setCopiado(false), 2000);
                                }}
                                className="shrink-0 rounded-full border border-joya-border px-3 text-xs hover:text-vino"
                            >
                                {copiado ? 'Copiada' : 'Copiar'}
                            </button>
                        </div>
                        <p className="mt-2 text-xs text-joya-gray">El token de verificación que pide Meta es el valor de WHATSAPP_VERIFY_TOKEN en tu .env.</p>
                    </div>

                    <div className={`${tarjeta} p-6`}>
                        <h2 className="text-lg font-medium text-tinta">Datos del servidor</h2>
                        <p className="mt-1 text-xs text-joya-gray">Se escriben en el archivo .env del hosting, nunca aquí. Esta lista solo dice si ya están.</p>
                        <ul className="mt-3 divide-y divide-joya-border">
                            <Estado nombre="WHATSAPP_TOKEN" ok={configuracion.whatsapp_token} />
                            <Estado nombre="WHATSAPP_PHONE_NUMBER_ID" ok={configuracion.whatsapp_phone_number_id} />
                            <Estado nombre="WHATSAPP_VERIFY_TOKEN" ok={configuracion.whatsapp_verify_token} />
                            <Estado nombre="WHATSAPP_APP_SECRET" ok={configuracion.whatsapp_app_secret} />
                            <Estado nombre="ANTHROPIC_API_KEY" ok={configuracion.anthropic_api_key} />
                            <Estado nombre="Cron (cada minuto)" ok={configuracion.cron} />
                            <Estado nombre="CHATBOT_LOCAL_URL (opcional)" ok={configuracion.local_url} />
                            {configuracion.local_url && <Estado nombre="CHATBOT_LOCAL_CF_ID / SECRET" ok={configuracion.local_protegido} />}
                        </ul>
                        {!configuracion.cron && (
                            <div className="mt-3 rounded-lg bg-amber-50 p-3 text-xs text-amber-800">
                                Sin el cron el bot responde igual, pero la espera la hace el servidor web y en un live con muchos mensajes puede ponerse lento. En Hostinger: Avanzado, Cron Jobs, cada minuto, con este comando:
                                <code className="mt-1.5 block break-all rounded bg-white px-2 py-1 text-[11px] text-tinta">{configuracion.comando_cron}</code>
                            </div>
                        )}
                        <p className="mt-3 text-xs text-joya-gray">
                            Responde: <code>{configuracion.proveedor === 'local' ? `${configuracion.local_modelo} (modelo local)` : configuracion.modelo}</code>{configuracion.respaldo && ', con el otro de respaldo'}. Asistente {configuracion.activo ? 'encendido' : 'apagado'} (CHATBOT_ACTIVO).
                        </p>
                    </div>
                </aside>
            </div>
        </WhatsappLayout>
    );
}
