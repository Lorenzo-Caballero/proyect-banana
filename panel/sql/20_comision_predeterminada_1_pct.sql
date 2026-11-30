-- El paquete actual cobra 1% de las cargas procesadas por el bot.
-- Solo cambia el DEFAULT para futuros registros; no modifica tasas guardadas
-- en clientes existentes, que pueden tener acuerdos individuales.
ALTER TABLE clientes
  ALTER COLUMN comision_pct SET DEFAULT 1.00;
