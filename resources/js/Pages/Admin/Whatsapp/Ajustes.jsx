import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import WhatsappLayout, { boton, input, tarjeta } from '@/Components/Admin/Whatsapp';

function Campo({ form, clave, etiqueta, ayuda, filas = 3, tipo }) {
    return (
        <div>
            <label className="mb-1.5 block text-sm font-medium text-joya-black">{etiqueta}</label>
            {tipo ? (
                <input type={tipo} step="0.01" min="0" value={form.data[clave]} onChange={(e) => form.setData(clave, e.target.value)} className={input} />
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

function ControlDelBot({ form, zona }) {
    const dias = (form.data.chatbot_horario_dias || '').split(',').filter(Boolean);
    const cambiarDia = (d) => {
        const nuevos = dias.includes(d) ? dias.filter((x) => x !== d) : [...dias, d];
        form.setData('chatbot_horario_dias', nuevos.sort().join(','));
    };

    return (
        <div className="space-y-4 rounded-xl border border-joya-border bg-humo/50 p-5">
            <div>
                <h2 className="text-lg font-medium text-tinta">Control del bot</h2>
                <p className="mt-0.5 text-xs text-joya-gray">Cuándo y cuánto puede responder Claude. Los mensajes siempre se guardan, aunque el bot no responda.</p>
            </div>
            <Interruptor form={form} clave="chatbot_respuestas_activas" etiqueta="Respuestas del bot encendidas" ayuda="Apagado: Claude no responde ningún chat (no se gasta nada)." />
            <Interruptor
                form={form}
                clave="chatbot_requiere_aprobacion"
                etiqueta="Aprobar cada chat nuevo antes de que responda"
                ayuda="Un número que escribe por primera vez queda 'Por aprobar' hasta que presiones 'Aprobar y que responda el bot'."
            />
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
            <div className="grid gap-4 sm:grid-cols-2">
                <Campo form={form} clave="chatbot_max_respuestas_chat_dia" etiqueta="Máximo de respuestas por chat al día" tipo="number" ayuda="Al llegar, el chat pasa a una persona. 0 = sin límite." />
                <Campo form={form} clave="chatbot_max_respuestas_dia" etiqueta="Máximo de respuestas al día (todos los chats)" tipo="number" ayuda="Al llegar, el bot deja de responder hasta mañana. 0 = sin límite." />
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
                {numero(d.respuestas)} respuestas · {numero(d.llamadas)} llamadas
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
        <WhatsappLayout activa="ajustes" titulo="Información del bot" descripcion="Lo que el bot sabe de la tienda además del catálogo. Si algo no está aquí, el bot no lo inventa y pasa el chat a una persona.">
            <div className="grid gap-6 lg:grid-cols-[1fr_360px]">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put('/admin/whatsapp/ajustes', { preserveScroll: true });
                    }}
                    className={`${tarjeta} space-y-5 p-6`}
                >
                    <ControlDelBot form={form} zona={zona} />
                    <h2 className="pt-2 text-lg font-medium text-tinta">Información de la tienda</h2>
                    <Campo form={form} clave="chatbot_nombre_tienda" etiqueta="Nombre de la tienda" filas={1} />
                    <Campo form={form} clave="chatbot_presentacion" etiqueta="Sobre la tienda" ayuda="Qué venden, de qué materiales, qué los hace distintos." />
                    <Campo form={form} clave="chatbot_horario" etiqueta="Horario, dirección y contacto" />
                    <Campo form={form} clave="chatbot_envios" etiqueta="Envíos" ayuda="A qué ciudades, por qué medio y cuánto tardan." />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Campo form={form} clave="chatbot_costo_envio" etiqueta={`Costo de envío (${moneda})`} tipo="number" />
                        <Campo form={form} clave="chatbot_envio_gratis_desde" etiqueta={`Envío gratis desde (${moneda})`} tipo="number" ayuda="Déjalo vacío si nunca es gratis." />
                    </div>
                    <Campo form={form} clave="chatbot_recojo" etiqueta="Recojo en tienda" ayuda="Dónde y en qué horario se puede recoger." />
                    <Campo form={form} clave="chatbot_politicas" etiqueta="Cambios, devoluciones y garantía" />
                    <Campo form={form} clave="chatbot_preguntas" etiqueta="Preguntas frecuentes" filas={6} ayuda="Una pregunta y su respuesta por párrafo: cuidado de las joyas, tallas, grabados, empaque de regalo…" />
                    <Campo form={form} clave="chatbot_instrucciones" etiqueta="Indicaciones para el bot" ayuda="Por ejemplo: ofrecer siempre la caja de regalo, o no prometer entregas el mismo día." />
                    <Campo form={form} clave="chatbot_mensaje_traspaso" etiqueta="Qué decir al pasar el chat a una persona" filas={2} ayuda="Opcional. Ejemplo: Te paso con Mila, ella te escribe en unos minutos." />
                    <Campo form={form} clave="chatbot_mensaje_pago_confirmado" etiqueta="Mensaje cuando verificas un pago" filas={2} ayuda="{pedido} se cambia por el número del pedido. Se envía al presionar Pago verificado." />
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
                        </ul>
                        <p className="mt-3 text-xs text-joya-gray">
                            Modelo: <code>{configuracion.modelo}</code>. Asistente {configuracion.activo ? 'encendido' : 'apagado'} (CHATBOT_ACTIVO).
                        </p>
                    </div>
                </aside>
            </div>
        </WhatsappLayout>
    );
}
