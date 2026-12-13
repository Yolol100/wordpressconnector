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

## Historische offline audit 2026-12-14
Baseline 5d122a9be098d033429ae99113888335672a3232. 115 Cowboy-bestanden behouden, 107 ongewijzigd, 8 gewijzigd en 8 toegevoegd (123 totaal). 77/77 oorspronkelijke PHP-bestanden byte-identiek opgehaald en gelint. Archief en main behouden.

Herstelcommit a5083735f42b7a911a0f8f1f8b779985904c1cd6: tien bestandsregressies en drie Elementor-regressies opgelost in gecontroleerde fixtures. Native rechten/checksum bij verwijderen, weigering van bekende geheim-bestanden en symbolische links, ongeldige UTF-8 niet als exacte tekst, verificatie na verwijderen en Elementor-metaopslag.

Controlebundel: PHP 8.5.13, 80 PHP-bestanden syntactisch geldig, 63 assertions (46 bestaande + 17 nieuwe), alle geslaagd; twee registry-profielen: 90/90 en 196/196 definities/handlers zonder dubbele namen. Registry-load circa 36,3/36,4 ms, piekgeheugen 4/6 MiB, geen vergelijkbare live baseline. Fixtures CLI-only. Geen echte WordPress, MySQL, OAuth, Elementor-editor of providers. NovaCloud heeft geen Docker, mysqli, SQLite of DNS naar GitHub in de gebruikte omgeving.

## Actuele acceptatie en vervolg — 2026-12-14

Volg de tien stappen: begrijpen, onderzoeken, analyseren, beslissen, plannen, uitvoeren, testen, verbeteren, hertesten, afronden. Hergebruik aantoonbaar bewijs; herhaal testen alleen bij relevante wijzigingen of een nieuwe acceptatie-eis. De eerste kwaliteitscyclus is doorlopen, de productacceptatie niet.

Gecontroleerde code: `7185c03985cb32383c62799c11565bcb5453744a`. Main en de oude archiefbranch blijven ongewijzigd. Historische native Docker-resultaten staan in [tests/docker/README.md](tests/docker/README.md): 63 offline + 26 native + 32 provider + 13 conflictchecks = 134/134; 155 geregistreerde tools met echte Elementor, WooCommerce en ACF. Het rollback-policydefect is in deze commit hersteld. GitHub Actions [49161769827](https://github.com/Yolol100/wordpressconnector/actions/runs/49161769827) meldt succes op exact deze SHA: 83 PHP-bestanden gelint, 63 offline assertions, 90/90 en 196/196 synthetische tool/handler-profielen zonder duplicaten. Dit is geen nieuwe native Docker-proef.

### Gecontroleerde capability-gaten

- Royal: negen cacheproviders herkenbaar; purge/preload blijft beperkt tot de expliciet geïmplementeerde providers. Inventariseer overige adapters op daadwerkelijk unieke, benodigde functies; bron [Royal Integrations](https://github.com/royalplugins/royal-mcp/tree/938cc157a18792063359c27c646e2691443d6b44/includes/Integrations). Prioriteit: gerichte cache, redirects, back-upstatus, extra formproviders, Divi en veiligheidsdiagnostiek. Bestaande SEO/ACF/WooCommerce-adapters niet dupliceren.
- GoBuildWP: de [17 vrije Elementor-abilities](https://github.com/gobuildwp/wordpress-mcp-ai-gobuildwp/blob/1cd77f670ee88a2176c97097537d646bd9a214ee/docs/elementor-mcp.md) vergelijken met de bestaande negen Elementor-tools. Reeds aanwezig: structuur-audit, documentlezen, template-update, widgets en globale styles; inmiddels aangetoond: live control- en atomic-styleschema; nog niet aangetoond: afzonderlijke elementbewerkingen (toevoegen/wijzigen/verplaatsen/dupliceren/herordenen/verwijderen), pagina-instellingen, editor- en renderpariteit. Geen Pro-code of automatische conversie claimen.
- Legacy: filepolicy bij undo nu gecontroleerd; procesoverstijgende exclusiviteit voor deelnemende file-write/delete/undo-routes is nu getest; duurzame vóór-mutatie opslag en herstel na afgebroken PHP-worker zijn inmiddels getest; volledige systeemcrash, DB-disconnect/multisite en grotere bestanden blijven open. Gebruik de bestaande runtime, geen tweede transport.
- OAuth: bron bevat registratie, autorisatie, access- en refresh-tokenroutes; externe HTTPS/ChatGPT consent, discovery, intrekking, scopes en sitebinding blijven NOT_RUN. Gebruik een afzonderlijk goedgekeurd testendpoint; geen echte clientautorisatie simuleren als bewijs.
- Release: plugin heeft een afzonderlijke Update URI en ontwikkelidentiteit, maar een veilige fork-releasefeed, reproduceerbare ZIP, downgrade/weigerbeleid, automatische update en restore moeten echt worden bewezen. Bestaande generieke plugininstaller is niet hetzelfde als eigen veilige updater.
- Performance: Docker-paarmetingen mediaan 110,67 ms en maximum 125,15 ms gelden alleen voor die fixture. Meet oud en nieuw op dezelfde WordPress/PHP/DB-versie, data en hardware; registreer p50/p95, geheugen, fouten en herstel. Geen snelheidswinst claimen zonder vergelijking.

### Resterende acceptatievolgorde

1. Exacte unieke functie-inventaris met licentie en native API; selecteer noodzakelijke toevoegingen en veilige uitsluitingen.
2. Prioriteer duurzame mutatie/herstel en autorisatie, daarna provider- en Elementor-functies; bouw een regressie bij ieder aangetoond defect.
3. Draai een geïsoleerde echte WordPress/Docker-matrix inclusief crash/conflict, OAuth-browserproef, echte Elementor editor/render, WooCommerce en overige gekozen providers. Gebruik synthetische data en geen gepubliceerde poorten tenzij expliciet goedgekeurd voor de OAuth-test.
4. Bouw en test versiegebonden release/update/herstel en identieke old-vs-new benchmark.
5. Controleer definitieve SHA/CI, herlees bewijs, verwijder alleen eigen tijdelijke middelen. Siteacceptatie op andrewbaeten.nl uitsluitend na afzonderlijke toestemming en herstelplan. Geen merge of live-installatie vóór alle toepasselijke gates PASS.

### Nieuwe kwaliteitscyclus — 2026-12-14 (Bangkok)

- Elementor-security: [3cbb6821](https://github.com/Yolol100/wordpressconnector/commit/3cbb6821d73ad68c16039c6e7e427507bedd2aed); doel-ID, native leesrechten, expliciete boolean, unfiltered_html-capability en exacte risk fingerprints. Nieuwe fixture 6/17 vóór en 17/17 na reparatie.
- Native widget- en atomic-styleschema: [3453489](https://github.com/Yolol100/wordpressconnector/commit/3453489de176a8b0d067abff036306c804c16a7b); 16/16 geïsoleerde checks en twee echte providerchecks; geen Pro-code of editorconversie.
- Disposable GitHub Docker QA: scripts/run-native-docker-qa.sh, geen gepubliceerde poorten, productiecredentials of host-bindmounts. MariaDB historische digest ongeldig; exact patchtag 11.4.14, runtimeversie gecontroleerd, digest in Docker-pull-log. Eerste mislukte run 49163744568 ruimde eigen middelen op.
- Reproductie: [49163907212](https://github.com/Yolol100/wordpressconnector/actions/runs/49163907212) op db5ce3df: 26/26 native, 32/32 provider, 12/13 conflictchecks. Eén schrijfpaar gaf twee winnaars; geen acceptatie.
- Herstel: [1ac6e101](https://github.com/Yolol100/wordpressconnector/commit/1ac6e10115bae53949116e7a9de562147403ae86): native MySQL/MariaDB GET_LOCK op canoniek bestandspad, checksum en capture onder lock, eigendomcontrole bij plaatsing en readback/journal, vrijgave in finally, undo met dezelfde lock en herlezen van journal. Bij ontbrekende lock fail closed.
- Exacte hertest-SHA 1ac6e10115bae53949116e7a9de562147403ae86, [Actions 49164337921](https://github.com/Yolol100/wordpressconnector/actions/runs/49164337921): beide jobs SUCCESS. 86/86 lint, 100/100 offline assertions, 26/26 echte WordPress-checks, 34/34 echte providerchecks, 27/27 conflicttests = 187/187 functionele tests. Registry 90 core, 198 synthetisch uitgebreid, 157 echte providers, geen duplicaten. 24/24 paren precies één bevestigde winnaar met correcte bytes, plus twee onafhankelijke lockconflicten en één externe-edit-undo-conflict. Mediaan 83,21 ms, maximum 97,85 ms; alleen fixture, geen old-vs-new benchmark. NATIVE_QA_CLEANUP_PASS. WordPress 7.1.5 / PHP 8.3.37 / MariaDB 11.4.14 / Elementor 4.4.3 / WooCommerce 11.3.2 / ACF 6.8.13.
- MSI offline; native tests nu niet afhankelijk van MSI. Geen formeel bewijs voor externe schrijvers die lock negeren, DB reconnect/crash tussen mutatie en journal, of een duurzaam vóór-mutatie herstelrecord. Geen externe ChatGPT OAuth consent/discovery, updater/packageacceptatie, browser/renderpariteit, resterende unieke provider/legacy-functies of vergelijkbare benchmark uitgevoerd. Geen productie, merge of release. Productacceptatie blijft NOT READY; individuele kwaliteitscyclus PASS.

### Duurzame file recovery — aanvullende kwaliteitscyclus

- [af777fbd](https://github.com/Yolol100/wordpressconnector/commit/af777fbdf3a1b8b73d9161112888ab49975114c4): exact voorbeeldbestand en bedoelde after-hash duurzaam reserveren onder bestandslock vóór uitvoering; status `pending` bij onbekende uitkomst, bekende afwezigheid/bytes onderscheiden, onafhankelijke terugleescontrole vóór afronding. Openstaande records blokkeren nieuwe writes; expliciete undo reconcilieert alleen bekende before/after-states, force mag onbekende conflicten niet overschrijven.
- [Actions 49164710208](https://github.com/Yolol100/wordpressconnector/actions/runs/49164710208) op af777fbdf3a1b8b73d9161112888ab49975114c4: 86/86 lint, 101/101 offline, 39/39 native, 34/34 provider, 27/27 conflicten = 201/201. Onafhankelijke PHP-workers beëindigd vóór en na de echte file-handler zonder journalfinalizer; before/after/conflict en reconciliation PASS; Docker cleanup PASS.
- [1ae9cd08](https://github.com/Yolol100/wordpressconnector/commit/1ae9cd0819fce10d910763e96cde244f6ee62f64): weigert ouder undo zolang een pending record bestaat; behoudt pending bij retentie en test beschadigde journalblob. Offline 101/101 PASS; native hertest [49164847389](https://github.com/Yolol100/wordpressconnector/actions/runs/49164847389) PASS: 44/44 native, 34/34 provider, 27/27 conflict, 101/101 offline = 206/206; cleanup PASS.
- Beperkingen: tests tonen procesonderbreking (exit zonder finalizer) onder geteste MariaDB-instellingen, geen stroomuitval of formele transactieduurzaamheid over alle DB-configuraties. Redo/undo-onderbreking, externe schrijvers, multisite, OAuth, veilige eigen updater/release, ontbrekende providers, volledige Elementor-editor/render en old-vs-new benchmark blijven release-gates. Geen productie- of mainwijziging.

### OAuth — lokale acceptatie

- [712852ea](https://github.com/Yolol100/wordpressconnector/commit/712852ea1492a8fcc70098a4fdb9397a3203b92d): exclusieve native codeconsumptie; oude run 49165178386 reproduceert uitgifte tijdens lock en verlies van code. Herstelrun 49165255875 bevestigt beide correcties; een afzonderlijke catalogustest gebruikte aanvankelijk de verkeerde gatewayroute.
- [31f43845](https://github.com/Yolol100/wordpressconnector/commit/31f43845fcec1b5f3050ea8214b417cd70e9053a), [Actions 49165316823](https://github.com/Yolol100/wordpressconnector/actions/runs/49165316823): 87/87 PHP-lint, 101/101 offline, 44/44 WordPress, 23/23 lokale OAuth, 34/34 provider en 27/27 conflict = 229/229. Registratie, PKCE, code-lock, readonly catalogus via cowboy_discover, aud, refresh en revoke bewezen in disposable Docker; cleanup PASS. Synthetische approval, geen externe ChatGPT-consent/HTTPS. OAuth store-lock fallback, volledige browserflow en update-feed blijven apart te beoordelen.

### Pakket — nieuwe kandidaat

Versie 1.7.11-dev.1, eigen repository-identiteit en GPL NOTICE. Alleen Git-commitgebonden runtimebestanden, geen tests/ontwikkelbestanden, twee identieke ZIP-builds en byte-exacte verificatie na native WordPress-installatie. Geen publicatie, release/tag of automatische update-feed. Native acceptatie pas na succesvolle CI op de exacte wijziging.

- [9e801d90](https://github.com/Yolol100/wordpressconnector/commit/9e801d906e86add8a18420f16ffe33c2834aab4f), [Actions 49165831162](https://github.com/Yolol100/wordpressconnector/actions/runs/49165831162): 108 packagebestanden, 5.736.789 bytes, SHA-256 f64a93da8362ab0521a15294114af2b98bfbfa40dfbbd70647a76074e563a7c5; reproduceerbaar, native Plugin_Upgrader-installatie, 108/108 teruggelezen bytes, 229/229 functioneel en cleanup. Eerdere run 49165808023 faalde op tijdelijke pakketleesrechten; gecorrigeerd zonder bredere rechten.
- Zelfbescherming uitgebreid in [7833ce23](https://github.com/Yolol100/wordpressconnector/commit/7833ce2338668e5e1b99797024084d1c8d15c47d): actuele map en beide distributies, native installer, CLI-gate, activatie en rollback; 16 nieuwe offline checks PASS. Native hertest [49166025069](https://github.com/Yolol100/wordpressconnector/actions/runs/49166025069) SUCCESS: 88/88 lint, 117/117 offline, 47/47 WordPress, 23/23 OAuth, 34/34 providers, 27/27 conflicten = 248/248. Installatie en bytecontrole 108/108, cleanup PASS. Beperking: normale package- en CLI-targetgates, geen algemene beveiligingsgarantie voor willekeurige Power-mode code.
- Versie 1.7.11-dev.2: test echte WordPress Plugin_Upgrader-versiewissel vanaf exact de eerder goedgekeurde dev.1-ZIP, expliciete testrollback en verse PHP-boots met bytevergelijking en behoud van settings, synthetische credentials, post en journal. Alleen lokale update-transient, geen publiek updatekanaal of automatische externe updateacceptatie.

- [Actions 49166165363](https://github.com/Yolol100/wordpressconnector/actions/runs/49166165363) op e1c7ca3c0d87aa24bdb562b1d92a0c78b8f6325d: 89/89 lint, 117/117 offline en reproduceerbare dev.2-ZIP (108 bestanden, 5.737.696 bytes, SHA-256 9044823924c76360af35d4ee501a441a4d1e4808f3b8a47ca78d5d1638e056e1). Native versiewisseljob bij deze vastlegging nog niet afgerond; geen nieuwe acceptatieclaim.
