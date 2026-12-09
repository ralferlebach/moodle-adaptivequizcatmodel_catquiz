# Changelog – adaptivequizcatmodel_catquiz

## Interne Version 2026120901 (09.12.2026; local_catquiz #64, D64c)

- **Widersprüchliche Antwort von CATquiz als technischer Fehler (local_catquiz #64 D64c):**
  `catquiz_handler::fetch_question_id()` antwortet `[Frage-ID, "", OK]` oder `[0, Meldung, Status]`. Bisher wurde eine
  Antwort, die beides sagt, falsch weitergegeben:
  - `[0, …, OK]` wurde ein regulärer Stop mit dem Code `statusok`.
  - `[Frage-ID, …, Fehlerstatus]` wurde eine Frage.

  Jetzt wirft `catquiz_item_administration::evaluation_for()` `enginecontractviolation` mit
  `adapter:contract:<Frage-ID>:<Status>:<Stopcode>`, ohne Stop, ohne Frage, der Versuch bleibt unverändert. Das ist
  derselbe Weg wie `hostbindingmissing`.
  - Stop-Vertrag, Bindung und legitime Stop-Regeln bleiben unverändert.
  - Antworten einer älteren CATquiz-Version ohne Status bleiben wie bisher.
- **Test:** `engine_contract_test` (5 Fälle; RED auf dem bisherigen Mapping, Zahn).

## Interne Version 2026120403 (04.12.2026; Nacharbeitsauftrag nach finaler CI vom 04.12.2026, 20:11)

- **#13 AK02 – zweite Verbindung frisch und zur Primärdatenbank:** `start_compensation::committed_view()` öffnete die
  zweite Verbindung mit `$CFG->dboptions`, wie sie sind. Mit einer Lese-Replica (`readonly`) gehen die Lesezugriffe einer
  Verbindung, die nichts geschrieben hat, an die Replica; hängt sie nach, fehlt ihr ein committeter Start, und er würde
  fälschlich zurückgenommen. Eine persistente Verbindung (`dbpersist`) mit gleichen Parametern kann die des Requests
  selbst sein, die ihre offene Transaktion sieht. Jetzt ohne beide Optionen (`committed_view_options()`), sonst wie die
  Site. Test `test_the_second_connection_reads_the_primary_fresh` (Zahn: ohne das Entfernen rot).
- **#13 AK02 – Lesefehler:** neue Fehler-Naht `settle:read` vor jedem Lesezugriff. Belegt
  (`test_a_failed_read_at_the_shutdown_takes_back_no_committed_start`): Was vor dem Fehler entschieden war, bleibt
  entschieden; ein committeter Start wird nicht zurückgenommen; die Exception erreicht `core_shutdown_manager`, der sie
  protokolliert und Rollback und Sitzungsschluss trotzdem ausführt (`catch (Throwable)` je Shutdown-Funktion).
- **#13 AK02 – unentschiedener Zustand ist folgenlos (Nachweis, keine Codeänderung):** Was ein unentschiedener Start
  hinterlässt, ist nur Sitzungs-Cache: die Startzeit unter einer Versuchs-ID ohne Zeile (gelesen nur vom Feedback eines
  bestehenden Versuchs; ein neuer Start derselben ID schreibt per `set()`), und eine Erneuerung der Fragestatistik, die
  den Eintrag der alten Generation schon gelöscht hat – rückgängig gemacht oder nicht, die Statistik kommt bei der
  nächsten Nutzung aus der Datenbank, wie nach jedem regulären Start. Keine Datenbankzeile: Versuch und CAT-Parameter
  gehen mit der Transaktion. `test_without_a_second_connection_the_shutdown_decides_nothing` prüft jetzt auch den
  Folgezustand: kein Versuch, keine CAT-Parameter, Statistik = Datenbank, ein neuer Start mit eigener ID und Startzeit.

## Interne Version 2026120402 (04.12.2026; konsolidierter Nacharbeitsauftrag vom 04.12.2026)

- **#13 AK01 – gespeichertes CAT-Modell:** `attempt_start::require_host()` prüft das CAT-Modell der Aktivität jetzt
  zusätzlich so, wie es gespeichert ist (`adaptivequiz.catmodel`), nicht nur im Objekt, das der Host übergibt. Ein
  veraltetes Objekt bringt also nichts mehr durch. Für `params_once()` bleibt es ohne eigene Sperre und ohne Index:
  Der Host legt einen Versuch nur unter der Sperre `adaptivequiz_attemptcreate_<Aktivität>_<Person>` an
  (`lifecycle::PERSON_LOCKS`), schreibt die Zeile und ruft den Callback in einer Transaktion
  (`lifecycle::initialize()`) und ruft ihn nach dem Commit nicht mehr. Eine Wiederholung nach dem Commit ändert nichts
  (`test_a_repeated_create_callback_changes_nothing`).
- **#13 AK02 – Shutdown ohne Reflection:** `start_compensation` liest kein Internum von `moodle_database` mehr; die
  `WeakReference` auf die äußerste Transaktion entfällt (Moodle hat dafür keine öffentliche API). Beim Shutdown mit
  offener Transaktion entscheidet eine zweite, frische Verbindung über die öffentliche Treiber-API: Sie sieht nur
  committete Zeilen. Nicht committet → zurücknehmen, committet → behalten. Das geschieht in der Shutdown-Funktion,
  also vor dem Rollback durch Moodle und vor dem Schreiben der Sitzung (`core_shutdown_manager::shutdown_handler`,
  Moodle 4.5/5.1/5.3). Damit bleibt auch ein früher zurückgerollter Start nicht dauerhaft unkompensiert, wenn danach
  eine neue Transaktion offen ist. Ein committeter Start, den die offene Transaktion löscht, bleibt erhalten. Lässt
  sich keine zweite Verbindung öffnen, bleibt es unentschieden, mit Debugging-Meldung. Mehrere Starts werden vom
  jüngsten an zurückgenommen, weil eine Erneuerung nur als jüngste zurückgenommen werden kann. Fremde Cache-Effekte
  bleiben unberührt (nur Werte, die der Start selbst gesetzt hat).
- **Tests:** neuer `start_shutdown_test` – ein eigener PHP-Prozess (`tests/fixtures/start_shutdown_child.php`) endet
  mit offener Transaktion; geprüft wird der echte Shutdown-Vertrag: Shutdown-Funktionen bei noch offener
  Transaktion, dann Rollback, am Ende keine Zeile, keine CAT-Parameter, keine Startzeit, Generation wie vorher.
  `start_lifecycle_test`: Fall „anderes CAT-Modell, wie gespeichert"; `test_a_committed_start_deleted_by_the_open_transaction_is_kept`;
  `test_without_a_second_connection_the_shutdown_decides_nothing` (Rückfall: unentschieden, mit Debugging-Meldung);
  der Test zum offenen Ende des Requests prüft jetzt beide nicht committeten Starts. Zahn-Test: Mit der alten Fassung
  werden die Shutdown-Tests bzw. der neue Fall rot.
- `.github/ci-required-tests.txt`: `start_shutdown_test` ist Pflicht.
- **CI-Hänger auf PostgreSQL (Testumgebung, keine Kernänderung):** Die zwei langsamen PG-Zellen des Laufs 47335171334
  (5.1/8.3 PHPUnit 106 min, 5.2/8.4 76 min; sonst 7–18 min) hängen an `link_functions_calibrated_test::
  test_backup_and_restore_keep_link_and_snapshot`. Ursache: Autovacuum vakuumiert die zwischen den Tests geleerten Frage-
  und Tag-Tabellen; danach steht `reltuples = 0` bei `relpages > 0`. Der Planer hält jede für etwa eine Zeile, und die
  Kernabfrage des Restores (`restore_stepslib.php`, `UPDATE {tag_instance} … IN (SELECT DISTINCT … {backup_ids_temp} …)`)
  liest dann je Tag die ganze Fragensammlung neu (Nested Loop): lokal 242 s und 246 s je Ausführung, 0 Zeilen geändert,
  Test 537 s statt 34 s (4.5). Ob eine Zelle das trifft, hängt vom Zeitpunkt des Autovacuums ab. Der Test führt auf
  PostgreSQL vor dem Restore `ANALYZE` für `question`, `question_versions`, `question_bank_entries` und `tag_instance`
  aus; ANALYZE zählt in der Transaktion des Tests dessen eigene Zeilen. Im selben Statistik-Zustand: 27 s; mit der
  alten Fassung nach 300 s abgebrochen. Die Kernabfrage bleibt unverändert.

## Interne Version 2026120401 (04.12.2026; Nacharbeitsauftrag vom 04.12.2026)

- **#13 AK01 – Start nur für den Versuch des Hosts, und nur einmal:** `post_create_attempt_callback` liest den Versuch
  aus der Datenbank, bevor es etwas schreibt (`local\attempt_start::require_host()`). Der Versuch muss existieren, in
  Bearbeitung sein, zur genannten Aktivität und zur Person der Zeile gehören, und die Aktivität muss dieses CAT-Modell
  nutzen. Sonst wirft der Callback einen technischen Fehler, und der Host rollt den Start zurück.
  `attempt_start::params_once()` legt die CAT-Parameter nur an, wenn es keine gibt. Ein wiederholter Callback findet
  sie und ändert nichts: keine zweite Zeile, keine zweite Einrichtung der Caches, die Startzeit bleibt. Ohne Sperre
  und ohne Index, weil die Zeile eines Starts nur in dessen eigener Transaktion sichtbar ist (in 2026120402 um den
  Sperrvertrag des Hosts präzisiert).
- **#13 AK02 – Rollback am Ende des Requests:** Ist am Ende des Requests noch eine Transaktion offen, rollt Moodle sie
  direkt nach den Shutdown-Funktionen zurück (`core_shutdown_manager`). `start_compensation::settle(true)` nimmt dann
  genau die Starts zurück, die in dieser Transaktion liefen: Startzeit und Erneuerung der Statistik. Ein vorher
  committeter Start und Starts anderer, beendeter Transaktionen bleiben unberührt; Letztere werden entschieden, sobald
  keine Transaktion mehr offen ist. Vorher blieben Startzeit und Erneuerung über den Rollback hinaus stehen. Die
  äußerste Transaktion wird beim Start schwach referenziert (`WeakReference`) und am Ende per Identität verglichen
  (in 2026120402 ersetzt, siehe oben).
- **Tests (`start_lifecycle_test`):**
  - `test_a_repeated_create_callback_changes_nothing`;
  - `test_the_create_callback_sets_up_nothing_for_an_attempt_that_is_not_the_hosts` mit fünf Fällen: keine Zeile,
    andere Aktivität, andere Person, anderes CAT-Modell, nicht in Bearbeitung;
  - `test_a_start_inside_a_transaction_open_at_the_end_of_the_request_is_taken_back`.

  Mit dem alten `lib.php` bzw. `start_compensation.php` rot, mit dem neuen grün (5.1 und 4.5).

## Interne Version 2026120301 (03.12.2026; Re-Audit vom 02.12.2026)

- **#13 Startkompensation:** `start_compensation::prepare()` erfasst den Start auch, wenn das Setup nach einem
  Schreibvorgang scheitert; als eigen gilt nur, was der Start geändert hat. Der Start ist über Aktivität und Person
  identifiziert: Ein Abbruch für eine Zeile einer anderen Aktivität oder Person mit derselben ID nimmt nichts zurück.
- **#13 Start im Rollback des Aufrufers:** Läuft der Start in einer Transaktion des Aufrufers und rollt dieser
  zurück, kommt kein Abbruch-Callback. `start_compensation::settle()` sieht am Ende des Requests nach: Fehlt die Zeile
  des Versuchs (gleiche ID, Aktivität und Person), wird zurückgenommen wie bei `abort()`. Steht die Zeile, wird der
  Datensatz vergessen. Ist noch eine Transaktion offen, wird nichts entschieden.
- **#13 Fehler an jedem Startschritt:** Ein Test-Fehlerpunkt (`start_compensation::simulate_fault`) liegt nach dem
  CAT-Insert sowie vor und nach den Cache-Writes. `start_lifecycle_test` prüft einen Fehler an jedem Schritt der echten
  Kette (Host-Insert, CAT-Insert, Cache, Host-Commit) und den verschachtelten Rollback.
- **Tests:** `lifecycle_race_test` nimmt den neuen Ausgang des Hosts (#27) auf: Löschen während des Starts ist `busy`,
  der Start läuft ganz weiter, die erneute Löschung lässt nichts zurück.

## Interne Version 2026120201

Adapter #13 (Lebenszyklus mit mod_adaptivequiz #27). Setzt mod_adaptivequiz 2026120201 voraus; geprüft mit local_catquiz
2026120201 und mod_adaptivequiz 2026120201.

- **Abbruch eines Starts (`post_abort_attempt_callback`):** Rollt der Host einen Start zurück, nimmt der Adapter genau
  zurück, was dieser Start außerhalb der Datenbank gesetzt hat (`local\start_compensation`):
  - die Startzeit dieses Versuchs im Sitzungs-Cache, nur solange es noch der Wert dieses Starts ist;
  - die Erneuerung der Fragenstatistik der Sitzung, nur wenn dieser Start sie um genau eins erhöht hat und keine
    spätere gefolgt ist (`catscale::undo_user_question_stats_renewal()`, ab local_catquiz 2026120201; ältere Engines:
    nicht zurückgenommen, gemeldet als „nicht bekannt“).
  - Idempotent: Ein zweiter Aufruf findet nichts mehr und ändert nichts. Die Zeile der CAT-Parameter geht mit dem
    Rollback des Hosts. Der Trace der Anfrage bleibt als Diagnose des gescheiterten Starts (Waisenklasse
    `trace_orphan`, Retention von local_catquiz).
  - Diagnose: Span `adapter:post_abort_attempt` mit `known`, `starttime`, `generation` (nur Flags).
- **Fehlende Bindung des Hosts:** Die Item-Administration fragt CATquiz nur für einen Versuch, den der Host wie
  erwartet gebunden hat (`catquiz_item_administration::require_host_binding()`): Versuch vorhanden; nach einer Antwort
  oder einem Zeitablauf hält er diese Usage, gespeichert; vor der ersten Frage keine oder diese. Sonst ein technischer
  Fehler `hostbindingmissing` (debuginfo `adapter:binding:<was>:<Versuch>:<Usage>`, nur IDs) – kein Stopp mit einem
  Grund, den der Versuch nicht hat.
- **Inventur (`lifecycle_inventory_callback`):** CAT-Versuche, Arbeitsstände, Parameter und Fähigkeiten, deren Versuch
  weg ist, als Klasse `orphan` für `lifecycle::inventory()` des Hosts; je Aktivität nur die Arten, die sie nennen.
  Liest nur (`orphan_inventory::for_lifecycle()`).
- **Tests:** `tests/local/start_lifecycle_test.php` (4 Tests: Kompensation exakt und idempotent, echter Rollback des
  Hosts mit den echten Callbacks, Bindung als technischer Fehler, Inventur bis `lifecycle::problems()`);
  `catquiz_item_administration_slot_reuse_test` bindet die Usage jetzt wie der Host.
- **Löschen räumt die CAT-Parameter auf:** `attempt_cleanup::delete_host_attempt_data()` löscht auch
  `adaptivequiz_cat_params` (Schritt `params`). Vorher blieb die Zeile bei jeder Löschung zurück (Befund aus dem
  Prozess-Test).
- **Echte Prozesse:** `tests/local/lifecycle_race_test.php` mit dem echten CAT-Modell. Reset und Löschen während der
  Auswahl (Halt bei `item:selected`), Löschen der Aktivität während eines Starts: nichts bleibt zurück. Der Test setzt
  `CATQUIZ_TESTING_SKIP_FEEDBACK` nach sich zurück; sonst liefen die Replays danach ohne Feedback (volle Suite, 02.12.).
- **Engine #174 DoD3:** `global_scale_running_estimate_test` prüft am Ende der echten Kette:
  - Wurzel und Primärskala getrennt, mit Teilskalen berichtet und Wurzel nicht, wie auf der LTI-Site;
  - Zeilen, CAT-Versuch, Bewertung und Abschluss;
  - eine zweite Finalisierung ändert nichts, auch nicht die Schritte der Fragennutzung.
- **Pins:** `.github/ci-partner-versions.txt` local_catquiz 2026120201, mod_adaptivequiz 2026120201.

## Interne Version 2026112701

local_catquiz #177 (lineare Schreiblast). Setzt weiter mod_adaptivequiz 2026111703 voraus; geprüft mit local_catquiz
1.3 2026112701 und mod_adaptivequiz 2026112301. local_catquiz verlangt diese Version des Adapters.

- **Aufräumen:** `attempt_cleanup` löscht die Ereignisse des Arbeitsstands (`local_catquiz_progress_steps`) im selben
  Schritt wie den Kopf. Bei einer Engine ohne die Tabelle wird der Schritt übersprungen.
- **Waisen-Inventur:** neue Klasse `progress_steps_orphan` (Ereignisse ohne Kopf); die Tabellengrößen enthalten die
  Ereignistabelle.
- **Tests:**
  - Aufräumen und Inventur mit Ereignissen;
  - die Löschkette nummeriert die Ereignisse mit dem CAT-Versuch um;
  - `two_attempts_one_session_test` und `longrun_test` lesen den Arbeitsstand über `progress::stored_structure()`.
- `ci-partner-versions.txt` nennt local_catquiz 2026112701.

## Interne Version 2026112301

CI-Werkzeugwechsel vom 23.11.2026 (moodle-plugin-ci 4.5.12: phpcs 4.0.4, moodle-cs 3.9.2). Setzt weiter mod_adaptivequiz
2026111703 voraus; geprüft mit local_catquiz 1.3 2026112301 und mod_adaptivequiz 2026112301.

- **Sprachdatei:** `highestlevel` und `highestlevel_help` in der Sortierfolge (moodle-cs `LangFilesOrdering`); dieselben
  14 Strings, nur die Reihenfolge.
- `ci-partner-versions.txt` nennt local_catquiz und Host 2026112301.

## Interne Version 2026111710

Re-Audit vom 22.11.2026. Setzt weiter mod_adaptivequiz 2026111703 voraus; geprüft mit local_catquiz 1.3 2026111714 (Nachweise
dort in `doc/re-audit-2026-11-22-nacharbeit.md`).

- **Engine #174 – die Globalskala über alle sechs Strategien:** `global_scale_running_estimate_test` spielt jetzt
  FASTEST, ALLSUBS, LOWESTSUB, HIGHESTSUB, RELSUBS und CLASSIC, jede auf zwei Skalenstrukturen: Items nur auf den
  Blattskalen, und gemischt (die Blätter der ersten Subskala geben ihre Items an die Subskala selbst ab). Nach jeder
  Antwort gilt wie bisher: endliche, bewegte Wurzelschätzung, volles N, positive SE; am Ende ist die Ergebniszeile der
  letzte Zustand.
- **CI – ein Lauf, eine Auslieferung:** `.github/ci-partner-versions.txt` nennt die Stände von local_catquiz und Host,
  mit denen diese Version geprüft wurde. Der Lauf wartet darauf (`await_dependencies.sh`, `AWAIT_PARTNERS`), jetzt auch
  auf local_catquiz. `.github/scripts/await_host_version.sh`, das seit dem Wechsel auf `await_dependencies.sh` nicht mehr
  benutzt wurde, ist entfernt.

## Interne Version 2026111709

Re-Audit vom 20.11.2026. Setzt weiter mod_adaptivequiz 2026111703 voraus; läuft mit local_catquiz 1.3 2026111712 (Nachweise dort in
`doc/re-audit-2026-11-20-nachweise.md`).

- **Engine #174 AK9/DoD7 – die Globalskala wird mit jeder Antwort geschätzt:** neuer Test
  `tests/global_scale_running_estimate_test.php`, durch Host, Adapter, Engine und Fragennutzung, mit den beiden
  Produktionslängen (LOWESTSUB 13, RELSUBS 17). Die Items liegen nur auf Enkelskalen. Nach jeder Antwort, vor der
  Finalisierung, gilt:
  - die Frage gehört zu einer Unter- oder Enkelskala;
  - N der Wurzel ist die Zahl der Antworten;
  - die Schätzung der Wurzel ist endlich und hat sich bewegt;
  - die SE der Wurzel ist endlich und positiv.

  Am Ende ist die Ergebniszeile der Wurzel der letzte Zustand (Fähigkeit, N, SE), ohne `global_scale_not_estimated`.
  Zahntest: Ohne Schätzung der Wurzel ist der Test rot.
- Pflichtliste der CI: 8 Tests (neu `global_scale_running_estimate_test`).
- `version.php` 2026111709.

## Interne Version 2026111708

Re-Audit 19.11.2026, Issues, CI und Lasttests. Setzt weiter mod_adaptivequiz 2026111703 voraus; läuft mit local_catquiz
1.3 2026111708 (Nachweise dort in `doc/re-audit-2026-11-19-nachweise.md`).

- **Longrun (P0, Host #17, local_catquiz #161/#168):** `tests/longrun_test.php` neu aufgebaut. Ein Versuch mit 150–250
  Fragen (`CATQUIZ_LONGRUN_ITEMS`, CI 250) aus einem gemischten Pool (Einfachauswahl, Wahr/Falsch, numerisch,
  Kurzantwort; `trace_scenario::add_other_question_types()`), mit dem ganzen Feedback-Pfad
  (`CATQUIZ_LONGRUN_FEEDBACK=1`, 512 MiB): je Request Trace, Request-ID und Spans; Speicher (PHP-Peak je Request,
  Prozess-Peak), gespeicherte Bytes von Feedback- und Progress-JSON; Synchronität Progress/Question Usage; ein
  Request, der nach der Antwort abbricht, und sein Wiederholen (Replay nach Serverabbruch: die Antwort zählt einmal,
  die nächste Frage kommt einmal); idempotente Finalisierung (eine zweite ändert nichts). Zweiter Test: zwölf Personen
  gleichzeitig in eigenen Prozessen (`CATQUIZ_LONGRUN_PARALLEL`, `CATQUIZ_LONGRUN_PARALLEL_ITEMS`, CI 12 × 150) – keine
  Fremdzuordnung, keine doppelte Frage, je Versuch eine Finalisierung. Workflow: Dispatch `longrun=true` → eigener
  Schritt in einer PostgreSQL-Zelle mit GNU time (RSS), JUnit, Zusammenfassung und Artefakt; läuft er nicht oder wird
  er übersprungen, ist der Schritt rot.
- `local\monitoring\request_simulator`: `play()` mit Optionen (`dieat`: Request bricht nach der Antwort ab; `retry`);
  `answer()` beantwortet jeden Fragetyp des Pools (richtig/falsch) statt nur Wahr/Falsch.
- **CI-Nachweis (P0):** `.github/scripts/ci_evidence.py` und `.github/ci-required-tests.txt` (7 Tests: `stop_matrix`,
  `stop_code`, `two_attempts_one_session`, `link_functions_calibrated`, `result_provider_information`,
  `scale_set_complete_replay`, `trace`). Jede PHPUnit-Zelle schreibt die eingebauten Commits und Versionen von Host,
  Adapter und Engine, Moodle, PHP und Datenbank in die Zusammenfassung des Laufs und ist rot, wenn einer dieser Tests
  nicht lief, scheiterte oder übersprungen wurde.
- `stop-contract.md` §3: Host #23 fachlich freigegeben (19.11.2026) – gültige Messung nach dem Minimum zählt trotz
  technischem Ende, Stoppcode bleibt `error`.
- Offen: STACK-Fragen im Longrun (auf den Runnern ist kein Maxima installiert); siehe Nachweisdokument §5.

## Interne Version 2026111707

Re-Audit 18.11.2026, Restarbeiten 19.11.2026. Setzt mod_adaptivequiz 2026111703 voraus (Schalter der Request-Messung);
local_catquiz 1.3 2026111707 pinnt dieses Tripel.

- Host #17: `adaptivequizcatmodel_catquiz_wants_request_timing()` – der Host misst nur, wenn der CATquiz-Trace an ist
  (Produktionsstandard aus). Test `trace_test::test_the_host_measures_only_with_the_trace`.
- Host #25: `tests/link_functions_calibrated_test.php` – alle sechs Linkfunktionen auf dem eingefrorenen Ergebnis eines
  echten Versuchs (LOWESTSUB-Replay, kalibrierte Simulationsbatterie), je beiderseits der Bestehensgrenze, gegen
  unabhängige geschlossene Formen (Fisher-Rao: Simpson über die aktuelle Testinformation); Gradebook, Wert für LTI AGS
  (`grade_get_grades()`), Snapshot, Abschluss. Dazu „keine Bewertung“ (GRADE_TYPE_NONE: keine Note, nicht 0; Messung
  gültig; Abschluss erfüllt), „nicht neu bewerten“ (keine Aufgabe, Note und Snapshot unverändert) und das Gegenstück,
  Sicherung mit Nutzerdaten und Wiederherstellung (Einstellungen, Snapshot, Note).
- Adapter #12: `stop_code_test::test_stored_status_numbers_of_every_version` (Statusnummern −1 bis 13, unbekannte);
  `tests/stop_matrix_test.php` – RELSUBS, LOWESTSUB, FASTEST, ALLSUBS, CLASSIC × reguläres Ende, nicht erreichbares
  Minimum (Abweisung vor dem Start mit Begründung, wie `attempt.php`), technischer Fehler, echte Versuche.
  `request_simulator` (v-3.0) wirft bei einer Abweisung vor der ersten Frage wie `attempt.php` statt den leeren
  Versuch abzuschließen. `stop-contract.md` §4/§5 ergänzt.
- local_catquiz #146 DoD3: `tests/two_attempts_one_session_test.php` – Versuch A läuft, B startet in derselben Sitzung
  auf demselben Pool, A wird fortgesetzt: keine Frage doppelt, keine Antwort verloren, Progress = Usage, A durch B
  unverändert.

## Interne Version 2026111706

Re-Audit Restarbeiten 18.11.2026. Setzt local_catquiz mit #174 voraus (1.3: 2026111706, 1.2: 2026111705).

- `tests/scale_set_complete_replay_test.php`:
  - Engine #174: in den Replays RELSUBS 17 und LOWESTSUB 16 hat die Globalskala ihre Ergebniszeile mit eigener
    Schätzung, N aller produktiven Antworten und SE.
  - Host #23 / Engine #172 / Adapter #12: neuer Fall `test_a_technical_error_ends_the_attempt_once` – ein echter
    technischer Fehler (Itemparameter verschwinden unter dem laufenden Versuch) vor und nach dem Minimum. Stoppcode
    `error`, CAT-Status 12, genau eine Finalisierung und ein Abschluss-Ereignis; Gültigkeit aus der Messung, Note und
    Abschluss genau für ein gültiges Ergebnis.
- `stop-contract.md` §3: technischer Fehler und Gültigkeit.

## Interne Version 2026111705

- CatQuizLab-Integrationsjob und Eingabe `catquizlab_ref` aus `moodle-plugin-ci-dev.yml` entfernt (nicht beauftragt);
  Verweise in `deletion-and-orphans.md` entsprechend gekürzt. Sonst wie 2026111704.

## Interne Version 2026111704

CI-Nacharbeitsauftrag #11/#164 vom 17.11.2026. Abhängigkeit unverändert: mod_adaptivequiz ab 2026111701. Die Tests setzen
local_catquiz mit dem Ergebnisvertrag #164 voraus (1.3: 2026111704, 1.2: 2026111703) und schlagen ohne ihn mit
Hinweis fehl – local_catquiz zuerst pushen.

- `tests/local/attempt_deletion_chain_test.php`: neuer Fall `test_id_domains_and_attempt_states` – ID-Domänen gekreuzt,
  gleich, getrennt; Zustände laufend, beendet, Wiederholung der Löschung, Host-Zeile vorher entfernt. Nichts von A über
  die CAT-ID übrig, B und C wertgleich (Fingerabdruck aller Felder), keine neuen Orphans, B setzt fort.
- `tests/scale_set_complete_replay_test.php` (#164): je Antwort höchstens eine Zwischenschätzung je Skala, als
  `provisional` des eigenen CAT-Versuchs und kein Referenzwert; nach dem Ende keine Zwischenschätzung, Ergebnisse mit
  SE, kein Default-`prior`; zweite Finalisierung ändert nichts (Ergebnisse, Note, Abschluss-Ereignis). Neuer Fall
  Timeout nach zwei Antworten über den Task `cancel_expired_attempts`: ungültiges Ende, keine Zwischenwerte, kein
  Startwert, kein Peer.
- CI: PHPUnit-Matrix um PHP 8.4 auf Moodle 5.1/5.2 und 5.3/MariaDB ergänzt.

## Interne Version 2026111703

Re-Audit vom 17.11.2026 (local_catquiz #172 DoD1/DoD3, Adapter #12, Host #23). Abhängigkeit unverändert: mod_adaptivequiz
ab 2026111701.

- Neu `tests/scale_set_complete_replay_test.php`: die beiden Versuche aus #172 als Replays durch Host, Adapter,
  Engine und Frage-Usage, ohne Mocks. RELSUBS endet nach 17, LOWESTSUB nach 16 von höchstens 25 Fragen (12 bis 25,
  3 bis 5 je Skala, kein Host-Minimum), jeweils mit leerem aktiven Skalensatz nach dem Minimum. Geprüft werden Engine-
  und Host-Stoppgrund (`stopscalescomplete` / `scalescomplete`), die Länge, die Frage-Usage (ein Slot je Antwort, keine
  Frage doppelt, keine nach dem Ende), genau ein Abschluss-Ereignis, das Ergebnis aus den Endwerten des CAT-Versuchs,
  die Note im Gradebook und der Abschluss nach der Regel „gültiges Ergebnis“. Die Antworten der Produktionsversuche
  sind nicht öffentlich; die Replays bilden ihre Form auf dem Simulations-Pool nach.
  - Rot vor dem Fix: Mit dem Rückfall von 2026100922 enden beide mit Host-Code `error`, mit dem Stand 2026111600 mit
    `noeligiblequestions`.
- CI: Das Warte-Skript heißt jetzt `.github/scripts/await_dependencies.sh` und ist dasselbe wie in local_catquiz;
  Selbsttest im Job „PHP lint“.

## Interne Version 2026111702

CI vom 17.11.2026: Der Adapter war vor dem Host gepusht worden. Seine CI klonte deshalb den alten Host-Stand und
scheiterte an Klassen und Konstanten, die erst der neue Host mitbringt (21 Fehler, 33 Fehlschläge, alle
`test_information_source` bzw. `stop_reason::SCALES_COMPLETE`). Neu: `.github/scripts/await_host_version.sh` (ab der nächsten Version `await_dependencies.sh`) liest die
in `version.php` verlangte Host-Version (2026111701) und wartet bis zu 15 Minuten, bis der Host-Zweig sie trägt. Danach
bricht der Lauf mit einer klaren Meldung zur Push-Reihenfolge ab. Ein beim manuellen Lauf festgelegter Host wird
nicht abgewartet. Am Plugin-Code ändert sich nichts.

## Interne Version 2026111701

Issues vom 16.11.2026. Abhängigkeit: mod_adaptivequiz ab 2026111701.

- #12 (P0, Stoppvertrag): `noremainingquestionsbeforeminimum` wird zum eigenen Host-Code `noeligiblebeforeminimum`
  (vorher wie „nach dem Minimum“). `stopscalescomplete` (local_catquiz #172) wird zu `scalescomplete`. Ein
  unbekannter Status bleibt neutral. Der Vertrag mit allen Codes, ihrer Bedeutung und der Trennung von Stoppcode und
  Ergebnisgültigkeit steht in `stop-contract.md`.
- mod_adaptivequiz #25: Der Ergebnis-Provider liefert die Testinformation der Itembatterie der Aktivität für die
  Fisher-Rao-Linkfunktion. Das sind die Items mit aktiven Parametern der Testskala und ihrer Teilskalen im CAT-Kontext
  des Tests, wie aktuell kalibriert. Test auf der Simulationskalibrierung: positive Information, Fisher-Rao gegen eine
  feste Simpson-Regel, Wirkung einer geänderten Itemauswahl.

## Interne Version 2026111600

CI vom 16.11.2026: `attempt_deletion_chain_test` löscht die Aktivität ab Moodle 5.2 über `core_courseformat`
(`formatactions::cm()->delete()`), weil `course_delete_module()` dort veraltet ist und die strenge Zelle an der
Deprecation scheiterte. Auf 5.1 bleibt es bei `course_delete_module()`. Am Plugin-Code ändert sich nichts.

## Interne Version 2026111503

Nacharbeitsauftrag 15.11.2026 (Critical-Friend-Re-Audit), Issues #10 und #11. Beschreibung: `deletion-and-orphans.md`.

- #11, Löschen als eine Transaktion (AK7): `attempt_cleanup` löscht alles oder nichts. Ein Fehler in einem Schritt
  rollt zurück und endet in `cleanup_failed_exception`; die Meldung nennt, was gelöscht werden sollte, und die
  Ursache. Derselbe Aufruf noch einmal schließt die Löschung ab. Zusammen mit mod_adaptivequiz ab 2026111501
  (v-3.0) gilt das für den ganzen Pfad: Aktivität, Versuch und Reset löscht der Host in derselben Transaktion
  wie der Adapter.
- #11, Nachweis über die echte Kette (AK3–AK6, DoD1–DoD3): `tests/local/attempt_deletion_chain_test.php`.
  - Zwei laufende echte Versuche mit gekreuzten Nummern; Löschen über `course_delete_module()`, `delete_course()`,
    `adaptivequiz_delete_attempt()` und den Reset.
  - Belegt sind: A vollständig weg, Zeile für Zeile; B und C unverändert; keine neue Waise; B setzt danach im
    selben CAT-Versuch fort.
  - Fehler in jedem Schritt; der Fortschritt aus der Zeit vor local_catquiz #101 bleibt (Negativtest).
  - RED mit dem Callback aus `main`: B verliert seinen Fortschritt, A's bleibt liegen.
- #11, Inventur (AK8): `cli/orphan_inventory.php` zählt verwaiste Zeilen nach wahrscheinlicher Ursache und Alter.
  Es liest nur; die Ausgabe enthält keine IDs und keine Personen. Bestand wird nicht verändert.
- #10: Dieser Zweig hatte keine Zelle mit PHP 8.1 oder älter (Moodle 5.1–5.3, PHP 8.3/8.4); unverändert.
- Abhängigkeit: mod_adaptivequiz ab 2026111501.

## Interne Version 2026111501

- #11 (Nacharbeitsauftrag 15.11.2026): Der Lösch-Callback verwechselt die Versuchs-IDs in diesem Zweig nicht. Seit
  2026101701 (#9) bestimmt `attempt_cleanup` die internen CAT-Versuche (`local_catquiz_attempts.id`) über die
  Host-Versuche der Instanz und löscht Fortschritt und Ergebnisse über diese interne ID; Kollisionen der beiden
  Namensräume sind getestet. Der beanstandete Code steht im Zweig `main` (2026082704); dort passt er zu dessen
  `local_catquiz` (Fortschritt über die Host-ID) und ist nur in Kombination mit `local_catquiz` ab 2026101701
  falsch. Instanzen mit Adapter vor 2026101701 und Engine ab 2026100922 (z. B. CLARA) brauchen dieses Update.
- Neue Tests: Bereinigung idempotent bei Wiederholung; dieselbe Person in beiden Aktivitäten behält ihre Ergebnisse
  aus der anderen. Zahntest: zusätzliches Löschen des Fortschritts über die Host-ID macht 5 von 6 Tests rot.

## Interne Version 2026102800

- Re-Audit 27.10.2026 zu #9: Am Code ändert sich nichts. Neu sind die Nachweise in
  `doc/evidence/re-audit-2026-10-27/issue-9-evidence.md`. Die Suite lief strikt auf 5.1, 5.2 und 5.3, je mit PostgreSQL
  und MariaDB, ohne Notices und ohne Deprecations. Außerdem enthalten: die Legacy-Suite auf 4.5 und der Vergleich der
  Duplizier-Tests mit Legacy.

## Interne Version 2026102600

- Re-Audit 26.10.2026 zu #9: Die Dev-CI prüfte nur Moodle 5.3, und `moodle-plugin-ci phpunit` ließ nur Warnings
  scheitern. Eine Notice oder Deprecation, wie die von #9, wäre grün durchgegangen. Jetzt läuft die Adapter-Suite auf
  Moodle 5.1, 5.2 und 5.3, je mit PostgreSQL 17 und MariaDB 11.4, und zusätzlich auf 5.3 mit PHP 8.4. PHPUnit wird
  direkt mit `--fail-on-notice --fail-on-deprecation` aufgerufen. Lokal ist derselbe Befehl auf allen sechs
  Kombinationen grün (98 Tests). Mit dem Duplizier-Test vor #9 wird er auf 5.2 und 5.3 rot. Der Langlauf bleibt auf
  5.3 / PHP 8.3 / PostgreSQL.

## Interne Version 2026102400

- #9: `tests/backup/duplicate_test.php` duplizierte mit `duplicate_module()` (seit Moodle 5.2 veraltet,
  MDL-86858) und löschte mit `course_delete_module()` (ebenso, MDL-86856). Die Adapter-Suite meldete deshalb auf
  5.2 und 5.3 eine Notice; die zweite Deprecation erschien erst, nachdem die erste behoben war. Jetzt nutzt der
  Test `core_courseformat\local\cmactions::duplicate()` und `::delete()`, wo die Methoden existieren; auf 5.1
  bleibt es bei den alten Funktionen. Die Weiche prüft die Methode, wie in mod_adaptivequiz. Die Prüfungen des
  Tests sind unverändert. Der Branch `ALiSe-v-1.2.0-legacy` (Moodle 4.5) ist nicht betroffen.

## Interne Version 2026101802

- local_catquiz #126 (Nacharbeitsauftrag 18.10.2026): Reproducer `tests/duplicate_question_reproducer_test.php`
  über Host, Adapter und CATquiz – Pilotfragen unter den ersten Fragen, eine Frage in zwei Skalen, Neuladen,
  ein veralteter zweiter Tab sendet eine schon verarbeitete Antwort, Fortsetzen –: jede Frage der Usage genau
  einmal, jede Antwort einmal gezählt, kein technisches Duplikat, ein Abschluss, eine Bewertung, gültiges
  Ergebnis. Zahn-Test: ohne QUBA-Ausschluss und ohne Registrierung der Pilot-Rückgabe rot (Duplikate).
- #6: Langlauf mit dem ganzen Feedbackpfad (`CATQUIZ_LONGRUN_FEEDBACK=1`, 512 MiB, Prozess-Peak im Ergebnis);
  optionaler schwerer CI-Schritt (`workflow_dispatch`, Eingabe `longrun`), der scheitert, wenn der Lauf
  übersprungen wurde.

## Interne Version 2026101801

- Issue #6 (Re-Audit 17.10.2026), Anteil des Adapters an der Versuchs-Timeline von local_catquiz:
  - Neue Spans `adapter:prepare_attempt_caches` (im Rückruf „Versuch angelegt“, neben
    `adapter:create_new_for_attempt`) und `adapter:fetch_question_id` (in `adapter:evaluate`). Alle
    Adapter-Spans tragen `meta.attemptid`.
  - Der Rückruf „Versuch angelegt“ nennt den Versuch der Timeline sofort: auch eine Anfrage, die vor der
    ersten Auswahl scheitert, hat ihren Trace.
  - Der Abschluss war nicht in der Timeline: Der Rückruf „Versuch beendet“ setzt jetzt den Versuch mit der Art
    `complete` (local_catquiz `timeline::KIND_COMPLETE`, sonst wie bisher) und misst
    `adapter:post_complete_attempt` ⊇ `adapter:attempt_finalizer`. Ein Prozess, der mehrere Versuche beendet
    (geplante Aufgabe Zeitlimit), schreibt je Versuch eine Zeile.
  - Neu laden: der Versuch wird nur noch bei eingeschaltetem Trace gelesen.
  - Mit local_catquiz 2026101703: Speicher je Span, Pseudo-Span `request` mit gemeinsamer Request-ID von
    Host und CATquiz, Prozess, Speicher und Fatal-Error-Auswertung (siehe `local_catquiz/doc/attempt-trace.md`).
  - Tests `tests/trace_test.php`: Trace aus ändert nichts und schreibt nichts, Trace an wählt dieselben
    Fragen; Host → Adapter → CATquiz als eine korrelierte Timeline (gemeinsame Request-ID, zeitliche
    Schachtelung); Abschluss-Anfrage; je beendetem Versuch eine Zeile.
  - Langlauf: `cli/measure_longrun.php` (p50/p95 je Span, Speicher- und QUBA-Wachstum je Item, Fatals, offene
    Spans, Request-IDs; mehrere Worker als eigene Prozesse) und `tests/longrun_test.php` (Gruppe `longrun`,
    nur mit `CATQUIZ_LONGRUN=1`; 160 Items aus 420). Messwerte: `attempt-trace-longrun.md`. Gemeinsame
    Klassen `local\monitoring\request_simulator` und `local\monitoring\longrun_stats`.
- `mod_form_extension::validation_callback()`: Mit einem anderen CAT-Modell war `$errors` undefiniert und die
  Rückgabe ein Typfehler; jetzt `[]`. Test `tests/local/catmodel/form/mod_form_extension_test.php`.
- Issue #8, Audit 18.10.2026: Die Recovery hat keinen Stichtag mehr. Kandidaten bestimmen Rekonstruierbarkeit
  (CAT-Versuch, beendet, Antworten gespeichert), Invalidität (kein gültiger Snapshot) und Idempotenz
  (Protokoll) – nicht das Startdatum; ein Versuch ohne `starttime` ist Kandidat wie jeder andere.
  `legacy_result_recovery::MIGRATION_SINCE` entfällt. Der Upgrade-Task läuft ohne Cutoff, auch ein früher mit
  Cutoff eingestellter. `--since` bleibt im CLI als optionaler Filter von Hand (dann `outside_window` wie
  bisher). Der Upgrade-Schritt 2026101703 stellt den Task erneut ein: was der alte Stichtag 14.07.2026
  ausließ, wird nachgeholt, bereits Protokolliertes übersprungen. Im Protokoll stehen `starttime` 0 (keine
  Startzeit) und `cutoff` 0 (kein Filter). Tests: Versuche vor und nach dem 14.07.2026 und ohne Startzeit,
  33/25 und 4/12 bleiben ungültig, gültige Globalskala mit heutigem Bereich über die Linkfunktion benotet,
  zweiter Lauf ändert nichts, Upgrade nach der alten Migration.

## Interne Version 2026101702

- Re-Audit 17.10.2026 (G3): Die CI checkt Host und CATquiz als Zweige aus; bei einem Lauf mit gemischten
  Ständen fehlten Host-Klassen oder Datensätze. Manuelle Läufe können beide jetzt auf feste Refs pinnen
  (`workflow_dispatch`-Eingaben `host_ref`, `catquiz_ref`), und jeder Lauf schreibt die verwendeten SHAs als
  Hinweis ins Protokoll – ein rotes Ergebnis lässt sich so einem Stand zuordnen.
- Zwei phpcs-Warnungen (Zeilenlänge) in `attempt_cleanup` und seinem Test behoben.

## Interne Version 2026100906

- Issue #8: Ältere CATquiz-Versuche mit ungültigem Snapshot wurden durch kein Upgrade und keinen Regrade
  neu bewertet. Ursache: Der Regrade der Aktivität nimmt vorhandene Snapshots bewusst nicht neu, und
  `snapshot_results` bearbeitet nur fehlende Snapshots. Die Recovery gab es bisher nur per CLI.
  - Das Upgrade auf 2026100906 stellt einmal den Ad-hoc-Task `task\recover_legacy_results` ein. Er führt
    die vorhandene `legacy_result_recovery` aus, mit festem Stichtag
    `legacy_result_recovery::MIGRATION_SINCE` = 14.07.2026 (Startzeit des CAT-Versuchs, 00:00 in der
    Zeitzone des Servers). Der normale Regrade bleibt unverändert.
  - Bewertet wird nur die Globalskala. `isprimary` und ein alter Grund `no_primary_scale` spielen keine
    Rolle. Bei `range_not_recorded` gilt der heutige Bereich der Globalskala, im Protokoll als
    `current_scale` ausgewiesen.
  - Neu: Mehr gestellte Fragen als das Maximum (33/25) sind ungültig (`max_questions_exceeded`, aus der
    zentralen Validierung von local_catquiz 2026100922/2026100923).
  - Robustheit: Ein Fehler bei einem Versuch oder einer Aktivität stoppt die übrigen nicht und steht im
    Task-Log. Snapshot, Note und Protokoll einer Aktivität werden gemeinsam geschrieben oder gar nicht.
    Ein Versuch, den die Neubeurteilung gültig gesetzt hat und dessen Snapshot noch keinen Prozentwert
    hat, bleibt Kandidat.
  - CLI und Task lesen den Stichtag gleich (`legacy_result_recovery::cutoff()`).
  - Tests: `legacy_result_recovery_test` +6, darunter der Weg Upgrade → Task → Gradebook mit gemischtem
    Bestand.

## Interne Version 2026100905

- CI-Fix: Die Spalte `rangesource` der Recovery-Tabelle `adaptivequiz_cat_recovery` war CHAR NOT NULL mit
  `''` als Vorgabe. XMLDB meldet das bei der Installation als Debugging-Meldung, und moodle-plugin-ci
  bricht dann `phpunit --install` ab (rote PHPUnit- und Behat-Läufe hier und in local_catquiz, die den
  Adapter mitinstallieren). Die Spalte ist jetzt NULL-fähig ohne Vorgabe; der Upgrade-Schritt 2026100905
  stellt bestehende Installationen um.

## Interne Version 2026100904

- Bewertung der Globalskala nach den Kriterien des Tests (Entscheidung vom 14.10.2026): Mindestfragen pro
  Skala und des Tests, maximaler Standardfehler, Fraction-Regel – angewandt auf N, Standardfehler und
  Fraction, die CATquiz für die Globalskala des Versuchs gespeichert hat, mit den Testeinstellungen des
  Versuchs (Progress, sonst die heutigen des Tests). Das Urteil der Strategie über die Skala zählt nicht
  mehr. Braucht local_catquiz 2026100918 (`global_scale_validity`); mit einem älteren CATquiz gilt das
  bisherige Urteil ohne die Darstellungsgründe. Die Recovery urteilt im Probelauf nach derselben Regel.
  Tests: `result_provider_test::test_verdict_on_the_global_scale` (10 Fälle),
  `::test_graded_on_the_global_scale`.

## Interne Version 2026100903

- **Bewertung auf der Globalskala** (Entscheidung vom 14.10.2026): Die Note ist das Ergebnis der
  Globalskala des Versuchs – der Testskala, auf der CATquiz ihn finalisiert hat –, nicht mehr das der
  Skala, die eine Strategie zuerst berichtet. Bewertbar ist sie, wenn sie statistisch gültig und gemessen
  ist; „nicht primär“, „Bericht abgeschaltet“ und „verborgen“ stehen dem nicht im Weg. Damit folgt auch die
  Abschlussregel „gültiges Ergebnis“ der Globalskala. Neue Gründe: `no_stored_result` (kein Ergebnis je
  Versuch gespeichert), `global_scale_missing`. Tests: `result_provider_test` (Globalskala, 6 Urteile;
  Globalskala des Versuchs statt der heutigen Testskala).
- **Recovery älterer Ergebnisse** (local_catquiz #137, Konzept „Legacy-Recovery“ vom 14.10.2026):
  `cli/recover_legacy_results.php --since=YYYY-MM-DD [--execute] [--attemptid=N] [--csv=DATEI]`, ohne
  `--execute` immer Probelauf. Triage: schon rekonstruiert, kein CAT-Versuch, vor dem Stichtag gestartet
  (`starttime`; leer = davor), nie beendet, keine gespeicherten Antworten → unverändert. Sonst: nach
  heutigen Regeln aus den Antworten beurteilt (`attempt_revalidator`), fehlender Bereich = heutiger Bereich
  der Skala, markiert; danach Snapshot und Gradebook über die Kette des Hosts. Jeder rekonstruierte Versuch
  wird in der neuen Tabelle `adaptivequiz_cat_recovery` protokolliert (alter Grund, Schritte, Bereich und
  Herkunft, Urteil, neuer Grund, Prozent, Code-Version); ein zweiter Lauf überspringt ihn. Das CLI wird
  ausgeliefert (`.gitattributes`). Tests: `local/recovery/legacy_result_recovery_test` (12 Fälle, u. a.
  4/12, Stichtag, Probelauf ändert nichts, Wiederholung ändert nichts).

## Interne Version 2026100902

- Issue #137 (CATquiz): Der Ergebnisbereich kommt aus dem beim Finalisieren eingefrorenen Bereich
  (`rangelower`/`rangeupper` der Personenparameter), nie aus der heutigen Skala. Fehlt er (Versuch vor
  CATquiz 2026100913 finalisiert), ist das Ergebnis ungültig mit Grund `range_not_recorded`; es wird
  kein Bereich erfunden.
- mod_adaptivequiz #20: Endet CATquiz einen Test, gibt der Adapter neben der Meldung den Grund als
  Code weiter (`local\catmodel\stop_code`): Maximum, Zielgenauigkeit (auch „Schätzung stabil“),
  keine passenden Fragen, Zeitlimit, technischer Fehler; unbekannte Status behalten ihren Namen
  und erhalten auf der Ergebnisseite einen neutralen Hinweis. Ein älteres CATquiz ohne Status
  liefert keinen Code.

## Interne Version 2026100901

- Issue #7: CATquiz als Ergebnisquelle im Ergebnisvertrag der Aktivität (mod_adaptivequiz #14):
  `local\catmodel\result\catquiz_result_provider`. Score ist die beim Finalisieren
  abgelegte Fähigkeit der primären Skala dieses Versuchs (`local_catquiz_personparams`,
  `isprimary`/`isvalid`), nicht der aktuelle Personenparameter und nie das `measure` der
  Aktivität. Bereich ist der Fähigkeitsbereich der Skala (Wurzelskala), den die Aktivität
  beim Abschluss mit dem Versuch festhält. Ungültig (u. a. Fraktion 0/1), nicht finalisiert,
  keine oder mehrdeutige primäre Skala, fehlender Bereich: kein bewertbarer Score, der
  Grund geht mit. Linkfunktion `linear`. Gradebook und Abschluss bleiben bei der Aktivität;
  die Note entsteht im Abschlussablauf, ohne dass die Ergebnisseite geöffnet wird.
  Benötigt mod_adaptivequiz 2026100902.

## Interne Version 2026100900

- mod_adaptivequiz #18: Rückruf `adaptivequizcatmodel_catquiz_completed_attempt_review_allowed()`.
  Die Aktivität fragt ihn, bevor sie dem Besitzer die Dateien der Fragen eines abgeschlossenen
  Versuchs ausliefert (Bilder, STACK-Grafiken in den Frage-Modals), auch bei inzwischen
  verborgener Aktivität. Freigabe nach der Testeinstellung „Fragen anzeigen“
  (`catquiz_showquestion`). Ohne passendes local_catquiz wird nichts freigegeben.

## 1.0.4 (interne Version 2026082704)

- **Fünf tote, nicht ladbare Klassen entfernen** – als **Git-Patch**
  `adaptivequizcatmodel_catquiz-remove-dead-classes.patch`, weil ein ZIP über
  einem vorhandenen Checkout keine Dateien löscht. Genau deshalb meldete der
  Wächtertest sie im letzten CI-Lauf erneut.
  - Betroffen: `difficulty_logit`, `cat_calculation_steps_result`,
    `cat_model_params`, `question_answer_evaluation`,
    `question_answer_evaluation_result`.
  - Ihr Namespace lautet `…\local\catmodel\local\…`, die Dateien liegen unter
    `classes/local/…`; das Verzeichnis `classes/local/catmodel/local/` existiert
    nicht. Keine der fünf war je ladbar.
  - **Namespace-Reparatur wäre der falsche Fix**: `cat_calculation_steps_result`
    importiert `mod_adaptivequiz\local\catalgorithm\difficulty_logit`, und diese
    Klasse existiert im Host-Modul **nicht** (verifiziert). Der tote Code zeigt
    also zusätzlich ins Leere. Produktiv genutzt werden durchgehend die Pendants
    aus `local_catquiz`.
  - Gegengeprüft: Patch gegen den tatsächlichen Repo-Stand anwendbar; danach alle
    vier Adapter-Suiten grün (9 Tests).

## 1.0.4 (interne Version 2026082703)

- **Slot-Reuse-Logik nachgezogen.** Dieses Repo hinkte der ausgelieferten Fassung
  hinterher: `evaluate_ability_to_administer_next_item()` rief
  `catquiz_handler::fetch_question_id()` **unbedingt zuerst** auf und sah erst
  danach auf den vorherigen Slot. Damit ist der Zweck verfehlt – ist das
  vorherige Item noch unbeantwortet (Reload oder Resume vor dem Absenden), legt
  `mod_adaptivequiz` einen **zweiten** Slot für dasselbe Item an, Question-Usage
  und CAT-Fortschritt laufen auseinander und der Versuch überschreitet seine
  konfigurierte Länge.
  - Neu wird der aktive Vorgänger-Slot **vor** der CAT-Auswahl geprüft und über
    `next_item::from_quba_slot()` wiederverwendet. Die Logik entspricht jetzt
    exakt der Fassung, die mit `mod_adaptivequiz` 3.0.0 ausgeliefert wird.
  - Das erklärt auch den Fehlschlag im ersten CI-Lauf
    (`TypeError: return_settings(): Return value must be of type stdClass, null
    returned`): Der Adapter lief in die CAT-Auswahl, obwohl er den Slot hätte
    wiederverwenden müssen.
- **Neuer Test** `catquiz_item_administration_slot_reuse_test`: Ein unbeantwortetes
  Vorgänger-Item wird in seinem eigenen Slot erneut ausgeliefert, **ohne** die
  CAT-Engine zu befragen; ein bereits bewertetes Item wird nicht wiederverwendet.
  Zahn-getestet.
  - Bewusst unter eigenem Namen abgelegt, damit ein bereits vorhandener
    `catquiz_item_administration_test` nicht überschrieben wird.

## 1.0.4 (interne Version 2026082702)

- **Neu: `attempts_report_url`-Callback.** Ohne ihn rendert `mod_adaptivequiz` die
  Versuchszahl auf der Aktivitätsseite als reinen Text
  (`attempts_number::when_custom_catmodel_in_use`) – eine Lehrkraft kam damit
  weder zu einer Versuchsübersicht noch zur Aktion „Close attempt". Der Callback
  verweist auf `local/catquiz/feedback.php` mit `courseid` und `instanceid`.
- **Neu: GitHub-Workflows** `moodle-plugin-ci-dev.yml` (lint-php → phpunit über
  PHP 8.1/8.2/8.3 × pgsql/mariadb) und `moodle-plugin-ci-main.yml` (volle Matrix
  auf `main`). Abgeleitet aus den Vorlagen von `local_catquiz`; Behat-, Grunt-,
  Mustache- und Jest-Schritte entfallen, da dieses Sub-Plugin weder `amd/` noch
  `templates/` noch `tests/behat/` besitzt.
- **Neu: Unit-Tests.**
  - `lib_test` pinnt den Callback-Vertrag zu `mod_adaptivequiz`: Auffindbarkeit
    über `get_plugin_list_with_function()`, Ziel-URL, und end-to-end, dass die
    Versuchszahl nur wegen dieses Callbacks zum Link wird.
  - `catquiz_item_administration_factory_test` pinnt die Interface-Verträge und
    die Methodensignatur zur Host-Schnittstelle.
  - `autoloading_test` stellt sicher, dass der Namespace **jeder** Klasse zu ihrem
    Pfad passt.
- **Entfernt: fünf nicht autoloadbare Klassen** (`difficulty_logit`,
  `cat_calculation_steps_result`, `cat_model_params`, `question_answer_evaluation`,
  `question_answer_evaluation_result`). Ihr Namespace lautete
  `…\local\catmodel\local\…`, die Dateien lagen aber unter `classes/local/…`; das
  Verzeichnis `classes/local/catmodel/local/` existierte nie. Per `class_exists()`
  verifiziert: **keine** von ihnen war ladbar.
  - Folgenlos, weil es tote Duplikate waren: `lib.php` und die Item-Administration
    importieren durchweg die Live-Klassen aus `local_catquiz`, und der adaptereigene
    `cat_calculation_steps_result` importierte `difficulty_logit` aus
    `mod_adaptivequiz`. Die fünf Dateien referenzierten nur einander.
  - Gegengeprüft: DB-Upgrade grün, und der vollständige Attempt-Durchlauf in
    `local_catquiz` (`test_all_wrong_attempt_drives_ability_down`, 55 Assertions)
    läuft unverändert.
- **Behoben: drei vorbestehende PHPDoc-Fehler** (`mod_form_extension`,
  `catquiz_item_administration`, `restore_subplugin`) – sonst wäre der neue
  Workflow schon im ersten Lauf rot gewesen.
- phpcs Exit 0, PHPDoc 0 Fehler, alle Unit-Suiten grün.
