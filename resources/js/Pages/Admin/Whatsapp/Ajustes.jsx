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

export default function Ajustes({ ajustes, webhook, webhook_bnb, configuracion, moneda }) {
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

                    <div className={`${tarjeta} p-6`}>
                        <h2 className="text-lg font-medium text-tinta">Cobro con QR de BNB</h2>
                        <p className="mt-1 text-xs text-joya-gray">
                            Con estos datos, cada pedido recibe su propio QR de BNB y el pago se confirma solo. Sin ellos, se usan los QR que subes a mano.
                        </p>
                        <ul className="mt-3 divide-y divide-joya-border">
                            <Estado nombre="BNB_ACCOUNT_ID" ok={configuracion.bnb_account_id} />
                            <Estado nombre="BNB_AUTHORIZATION_ID" ok={configuracion.bnb_authorization_id} />
                            <Estado nombre="BNB_CLAVE_NOTIFICACION" ok={configuracion.bnb_clave_notificacion} />
                        </ul>
                        {configuracion.bnb_account_id && configuracion.bnb_prueba && (
                            <p className="mt-3 text-xs text-joya-gray">Conectado al ambiente de pruebas de BNB.</p>
                        )}
                        {webhook_bnb && (
                            <>
                                <p className="mt-3 text-xs text-joya-gray">URL para el aviso de pago. Dásela a BNB; no la compartas con nadie más.</p>
                                <input readOnly value={webhook_bnb} className={`${input} mt-2 text-xs`} onFocus={(e) => e.target.select()} />
                            </>
                        )}
                    </div>
                </aside>
            </div>
        </WhatsappLayout>
    );
}
