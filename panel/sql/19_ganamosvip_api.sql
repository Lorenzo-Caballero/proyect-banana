-- Credenciales y sesión de API de GanamosVIP por cliente.
-- La clave API, la contraseña y la cookie de sesión se almacenan cifradas con
-- AES-256-GCM bajo CRM_SECRET_ENCRYPTION_KEY, independiente de JWT_SECRET.
-- Nunca se devuelven al CRM. La clave maestra se configura fuera del repo.

USE goldpaw_control;

ALTER TABLE clientes
  ADD COLUMN IF NOT EXISTS agente_api_key_enc TEXT NULL AFTER agente_password;

ALTER TABLE clientes
  ADD COLUMN IF NOT EXISTS agente_api_password_enc TEXT NULL AFTER agente_api_key_enc;

ALTER TABLE clientes
  ADD COLUMN IF NOT EXISTS agente_api_session_enc TEXT NULL AFTER agente_api_password_enc;

ALTER TABLE clientes
  ADD COLUMN IF NOT EXISTS agente_api_agent_id BIGINT UNSIGNED NULL AFTER agente_api_session_enc;

ALTER TABLE clientes
  ADD COLUMN IF NOT EXISTS agente_api_verificado_en DATETIME NULL AFTER agente_api_agent_id;
