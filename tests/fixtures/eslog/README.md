e-SLOG 2.0 e-invoice schemas, copied unchanged on 2026-12-23 from the
documentation package "e-SLOG 2.0, August 2020" that the Chamber of Commerce
and Industry of Slovenia (GZS) publishes at https://www.epos.si/eslog:

- https://epos.si/assets/docs/e-SLOG-2.0-08-2020-SL.zip
- https://epos.si/assets/docs/e-SLOG-2.0-08-2020-EN.zip

Both archives hold the same two files:

- `eSLOG20_INVOIC_v200.xsd`: the invoice schema, namespace `urn:eslog:2.00`
  (sha256 cc6cd50a390e0f5db72f42a532e2fc6947d7346c52f71c54be86db0c0f9c9fce)
- `xmldsig-core-schema.xsd`: the W3C XML signature schema it imports
  (sha256 95662daef3f30b699409017fac9e210e8f8870e9268de7496fed3d0d75ab058f)

The documentation allows free use of the schemas and does not allow changing them.

The tests validate Birokrat's e-SLOG export (`EslogInvoiceWriter`) against them.
The VAT treatment of an issuer that is not registered for VAT follows
"Pojasnilo o uporabi davčnih kod v e-računih e-SLOG 2.0" (National e-invoice
forum, FURS and UJP, December 2024), linked from the same page:
https://epos.si/assets/images/Pojasnilo-o-uporabi-dav%C4%8Dnih-kod-v-eSLOG-2.0.pdf

When GZS publishes a newer version, add it here and update `EslogInvoiceWriter`.
