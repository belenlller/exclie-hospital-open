# Autoridades certificadoras del SAT (e.firma / FIEL de producción)

Fuente: `http://omawww.sat.gob.mx/tramitesyservicios/Paginas/documentos/Cert_Prod.zip`, descargado 2026-10-19 desde dos
redes distintas con el mismo SHA-256 `c58f3fe92e23d1c82cee46e8b2356b69b0e216b23bbec86eefdc280822ad6af7`.
Las AC del SAT verifican contra las raíces de Banxico (ARC5/ARC6/ARC7) del mismo paquete.

- `ac/`: AC5 (vence 2027-05-03), AC6 y AC7 — emisoras vigentes de e.firma. AC0-AC4 ya vencieron (sus certificados también).
- `ocsp/`: certificados del responder OCSP del SAT por AC.

Al subir una e.firma se exige que la firme una de estas AC (`CertificateInspector`). Cuando el SAT publique una AC nueva,
agregar su PEM aquí.
