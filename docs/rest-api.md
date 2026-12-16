# REST-API für den Ticket-Desk

Namespace: `feuer-kontaktform/v1`. Authentifizierung über das WordPress-Login-Cookie mit `X-WP-Nonce` (`wp_create_nonce('wp_rest')`). Jede Route prüft die Rollenrechte aus *Einstellungen → Berechtigungen*:

- `tickets_view` für alle GET-Routen
- `tickets_reply` für alle ändernden Routen

| Methode | Route | Zweck |
|---|---|---|
| GET | `/meta` | Abteilungen, Themen, Teammitglieder, Zähler je Ansicht, Statusbezeichnungen, Rechte des aktuellen Benutzers |
| GET | `/tickets` | Liste mit Paginierung (`page`, `per_page` ≤ 100) und Filtern (`view`, `status`, `search`, `department_id`, `topic_id`, `assigned` = `me`/`none`/ID, `date_from`, `date_to`, `order`, `orderby`). Gesamtzahl in `X-WP-Total`, Seiten in `X-WP-TotalPages`. `excerpt` enthält den Anfang der letzten Nachricht des Absenders |
| GET | `/tickets/{id}` | Anfrage mit Verlauf, internen Notizen und `allowed_actions` |
| POST | `/tickets/{id}/workflow` | `action`: `spam`, `unspam`, `trash`, `untrash`, `archive`, `unarchive`, `open`, `in_progress`, `resolve`. Nicht erlaubte Übergänge liefern 409 |
| POST | `/tickets/{id}/assign` | `user_id` (0 = Zuständigkeit entfernen) |
| POST | `/tickets/{id}/block` | Absender blockieren oder freigeben: `blocked` = true/false. Beim Blockieren geht die Anfrage in den Spam |
| POST | `/tickets/{id}/notes` | `body`: interne Notiz |
| POST | `/tickets/{id}/reply` | `message`: Antwort per E-Mail an den Absender (gesperrt für Spam, Archiv, Papierkorb) |
| POST | `/tickets/bulk` | `ids` (max. 200) und `action`; Antwort nennt geänderte und übersprungene IDs |

Antworten enthalten keine IP-Adressen, User-Agents oder Zugriffstoken.

## Übersicht, Automatisierung und Benachrichtigungen (ab 3.8.0)

| Methode | Route | Recht | Zweck |
|---|---|---|---|
| GET | `/reports?days=7\|30\|90\|365` | `tickets_view` | Zähler für jetzt und Auswertung für den Zeitraum (Kennzahlen, Verlauf je Tag, nach Abteilung, Person, Eingangsweg, Priorität) |
| GET, POST | `/desk-settings` | `settings_manage` | Regeln, Textbausteine, Bürozeiten, Abwesenheitsnotiz, Fristen, Aufräumen und Statusseite |
| GET, POST | `/notification-channels` | `settings_manage` | Website-weite Wege Web-Push und Signal (der private VAPID-Schlüssel wird nie ausgegeben) |
| GET, POST | `/me/notifications` | `tickets_view` | Eigene Auswahl: Ereignis × Weg, Signal-Nummer |
| POST | `/me/notifications/test` | `tickets_view` | Testnachricht an sich selbst auf allen eingerichteten Wegen |
| POST, DELETE | `/me/push-subscriptions` | `tickets_view` | Browser für Web-Push an- oder abmelden (höchstens 10 je Person) |

`GET /tickets/{id}` enthält zusätzlich `status_url`, wenn die Statusseite eingeschaltet ist. `share_url` (auch in der Liste) führt angemeldet zur Seite, auf der das Team Links zum Teilen erstellt.

## Abteilungen und Warteschlange „Allgemein“

| Methode | Route | Recht | Zweck |
|---|---|---|---|
| POST | `/tickets/{id}/department` | Administrator (`manage_options`) | `department_id` (0 = „Allgemein“). Speichert die Abteilung, öffnet Anfragen aus der Quarantäne und sendet der neuen Abteilung die Anfrage mit geschütztem Link. Antwort: Anfrage-Details plus `routing` (`message`, `notified`) |
| GET | `/tickets?general=1` | `tickets_view` | Nur Anfragen ohne Abteilung |

`GET /meta` enthält `general_name` und `current_user.can_route`.

E-Mails an `postfach+kurzname@domain` eines Ticket-Postfachs werden beim Import der aktiven Abteilung mit diesem Kurznamen (Slug) zugeordnet.
