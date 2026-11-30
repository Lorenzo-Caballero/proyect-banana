-- Plataforma de juego por tenant. Ejecutar en goldpaw_control antes de
-- desplegar el panel/provisionador que presenta y respeta este selector.
-- Los clientes existentes quedan explícitamente en el adaptador legacy de
-- Ganamos Online. Ningún tenant cambia de plataforma por esta migración.

USE goldpaw_control;

ALTER TABLE clientes
  ADD COLUMN IF NOT EXISTS plataforma_juego
    ENUM('ganamos_online','ganamos_vip') NOT NULL DEFAULT 'ganamos_online'
    AFTER producto;

UPDATE clientes
   SET plataforma_juego = 'ganamos_online'
 WHERE plataforma_juego IS NULL OR plataforma_juego = '';
