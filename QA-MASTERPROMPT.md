# Masterprompt — Webactueel MCP integratie en eindacceptatie

Werk autonoom op de actuele, teruggelezen integratiebranch van Yolol100/wordpressconnector. Gebruik WordPress Quality Architect en Webactueel-workflow. Cowboy MCP is de enige runtime. Vergelijk de vastgelegde GPL-bronnen van Royal MCP, GoBuildWP en de oude Connector. Behoud licenties, unieke nuttige functies en de herstelbare oude branch. Importeer geen Pro-code, tweede transport, dubbele toolnaam of automatische externe koppeling.

1. Leg de exacte commit, upstreamversies, runtime en bewezen bevoegdheden vast. Vergelijk publieke entrypoints, functies, schemas, handlers, capabilities, dependencies en herstelgedrag. Kies per ontbrekende unieke functie hergebruik, adapter of gemotiveerde uitsluiting.
2. Reproduceer fouten met een geldige test. Herstel de oorzaak binnen de bestaande architectuur. Voer regressies en relevante bestaande tests opnieuw uit. Weiger stale checksums, ongeldige targets, blinde retries en rechtenuitbreiding.
3. Controleer registratie, syntax, inputgrenzen, native WordPress-capabilities, OAuth/sitebinding, least privilege, secret/path-isolatie, logging, timeouts en foutstatus. Behoud een duurzaam herstelpunt vóór mutaties; bewijs readback, concurrentie en recovery met onafhankelijke processen.
4. Voer `python3 scripts/check-unified.py` uit op de exacte kandidaat. Test vervolgens echte geïsoleerde WordPress/database, ondersteunde PHP-versies, pluginactivatie, afwezige en aanwezige providers, WordPress/Elementor/WooCommerce read/write/undo, admin/browser, updates en installatiepakket. Gebruik officiële WordPress- en MCP-documentatie. Bij geblokkeerde toegang: NOT_RUN en reden, geen bypass.
5. Meet prestaties met dezelfde versies, data, workload en omgeving vóór/na. Rapporteer timing, geheugen en spreiding. Claim geen versnelling op basis van registry fixtures.
6. Zorg voor een eenduidige release-identiteit en reproduceerbare ZIP zonder tests, devbestanden of secrets. Controleer CI op de definitieve SHA. Geen merge, release, live sitewijziging of verwijdering van de oude actieve plugin zolang echte acceptatie en bevoegdheid ontbreken. Uitsluitend andrewbaeten.nl als uiteindelijke siteacceptatiedoel. Ruim alleen eigen tijdelijke bestanden op; behoud de archiefbranch.

## Bronnen
- https://developer.wordpress.org/plugins/security/checking-user-capabilities/
- https://developer.wordpress.org/news/2025/12/how-to-add-automated-unit-tests-to-your-wordpress-plugin/
- https://developer.wordpress.org/news/2026/05/getting-started-writing-wordpress-e2e-tests-with-playwright/
- https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/
- https://developer.wordpress.org/plugins/developer-tools/helper-plugins/
- https://developer.wordpress.org/plugins/plugin-basics/header-requirements/
- https://modelcontextprotocol.io/specification/

## Audit 2026-12-14
Baseline 5d122a9be098d033429ae99113888335672a3232. 115 Cowboy-bestanden behouden, 107 ongewijzigd, 8 gewijzigd en 8 toegevoegd (123 totaal). 77/77 oorspronkelijke PHP-bestanden byte-identiek opgehaald en gelint. Archief en main behouden.

Herstelcommit a5083735f42b7a911a0f8f1f8b779985904c1cd6: tien bestandsregressies en drie Elementor-regressies opgelost in gecontroleerde fixtures. Native rechten/checksum bij verwijderen, weigering van bekende geheim-bestanden en symbolische links, ongeldige UTF-8 niet als exacte tekst, verificatie na verwijderen en Elementor-metaopslag.

Controlebundel: PHP 8.5.13, 80 PHP-bestanden syntactisch geldig, 63 assertions (46 bestaande + 17 nieuwe), alle geslaagd; twee registry-profielen: 90/90 en 196/196 definities/handlers zonder dubbele namen. Registry-load circa 36,3/36,4 ms, piekgeheugen 4/6 MiB, geen vergelijkbare live baseline. Fixtures CLI-only. Geen echte WordPress, MySQL, OAuth, Elementor-editor of providers. NovaCloud heeft geen Docker, mysqli, SQLite of DNS naar GitHub in de gebruikte omgeving.

## Open releaseblokkades
- Volledige unieke Royal/GoBuildWP/legacy-capabilitymapping en port; drie extra toolfuncties zijn geen volledige samenvoeging.
- De bestaande file rollback-route moet dezelfde native path/capability-policy en onafhankelijke herstel-readback toepassen. Duurzame vóór-mutatiereservering van herstelgegevens en exclusiviteit tegen parallelle writes niet bewezen. Bij onverwachte Elementor partial mutation moet herstelrecord behouden blijven. Oude Power Mode, key-fallback en overige gevoelige upstreamacties vereisen review.
- Echte WordPress/PHP-compatibiliteitsmatrix, providerfuncties, OAuth, browser, echte database-journal, herstel, releasepakket/updater, prestatievergelijking en siteacceptatie ontbreken. Geen installatie-GO.
