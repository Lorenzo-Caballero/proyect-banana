-- Permite solicitar desde el CRM la aprobación manual de una petición de
-- depósito. El worker autenticado en el panel fija el bono y confirma la
-- operación; el navegador nunca llama directamente a Ganamos.
ALTER TABLE peticiones_carga
    ADD COLUMN IF NOT EXISTS aprobar_pedido_en DATETIME NULL AFTER rechazo_por,
    ADD COLUMN IF NOT EXISTS aprobar_por VARCHAR(60) NULL AFTER aprobar_pedido_en,
    ADD COLUMN IF NOT EXISTS bono_manual_pct DECIMAL(5,2) NULL AFTER aprobar_por;
