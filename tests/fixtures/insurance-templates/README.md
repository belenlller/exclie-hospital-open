# Plantillas de aseguradora de prueba

Formatos FICTICIOS para las pruebas de `InsuranceReportService` (no son de ninguna aseguradora):

- `DEMO-ACROFORM`: el tipo AcroForm (el mapa de campos es una lista; se llenan los campos del PDF).
- `DEMO-OVERLAY`: el tipo «escribir encima» (el mapa da página y posición de cada campo), con dos hojas.

Los PDF son hojas en blanco mínimas. Las pruebas apuntan `informes.templates_path` a esta carpeta.
