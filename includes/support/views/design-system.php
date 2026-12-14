<?php
/**
 * Design-system showcase: every token group and .fk- component on one page.
 * Opened via Kontaktform → Design-System (settings permission).
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

$fk_swatches = [
    'Flächen' => ['--fk-color-bg' => 'Hintergrund', '--fk-color-surface' => 'Fläche', '--fk-color-surface-subtle' => 'Fläche dezent', '--fk-color-surface-sunken' => 'Fläche vertieft', '--fk-color-border' => 'Linie', '--fk-color-border-strong' => 'Linie stark'],
    'Text' => ['--fk-color-text' => 'Text', '--fk-color-text-muted' => 'Text gedämpft', '--fk-color-text-subtle' => 'Text dezent'],
    'Akzent & Signale' => ['--fk-color-accent' => 'Akzent (Farbschema)', '--fk-color-accent-hover' => 'Akzent Hover', '--fk-color-info' => 'Info', '--fk-color-success' => 'Erfolg', '--fk-color-warning' => 'Warnung', '--fk-color-danger' => 'Gefahr'],
];
$fk_statuses = ['open' => 'Offen', 'in_progress' => 'In Bearbeitung', 'pending' => 'Wartet auf Antwort', 'quarantined' => 'Quarantäne', 'resolved' => 'Erledigt', 'archived' => 'Archiviert', 'spam' => 'Spam'];
$fk_priorities = ['low' => 'Niedrig', 'normal' => 'Normal', 'high' => 'Hoch', 'urgent' => 'Dringend'];
$fk_tickets = [
    ['code' => '10482731', 'subject' => 'Anmeldung Jugendfeuerwehr für meinen Sohn', 'from' => 'Anna Beispiel', 'dept' => 'Jugendfeuerwehr', 'status' => 'open', 'priority' => 'normal', 'time' => 'vor 12 Min.', 'unread' => true, 'current' => true],
    ['code' => '10482714', 'subject' => 'Brandschutzerziehung im Kindergarten Sonnenschein', 'from' => 'Kita Sonnenschein', 'dept' => 'Brandschutzerziehung', 'status' => 'in_progress', 'priority' => 'high', 'time' => 'vor 2 Std.', 'unread' => false, 'current' => false],
    ['code' => '10482690', 'subject' => 'Rückfrage zur Rechnung Sicherheitswache', 'from' => 'Max Wehr', 'dept' => 'Verwaltung', 'status' => 'pending', 'priority' => 'urgent', 'time' => 'gestern', 'unread' => false, 'current' => false],
];
?>
<div class="wrap feuer-design-system">
    <div class="fk-ui" id="fk-design-root" style="margin: 20px 20px 0 0;">
        <div class="fk-row" style="justify-content: space-between; margin-bottom: 28px;">
            <div class="fk-stack" style="gap: 6px;">
                <span class="fk-eyebrow">Kontaktform · Design-System</span>
                <h1 class="fk-title">Bausteine der neuen Oberfläche</h1>
                <p class="fk-muted">Alle Farben, Schriften und Komponenten kommen aus <code class="fk-mono">fk-tokens.css</code> und <code class="fk-mono">fk-components.css</code>. Die Akzentfarbe folgt dem Admin-Farbschema unter Profil → Farbschema.</p>
            </div>
            <span class="fk-badge fk-badge--info">Stil: WordPress-nativ</span>
        </div>

        <div class="fk-stack" style="gap: 24px;">
            <section class="fk-card">
                <div class="fk-card__header"><h2 class="fk-heading">Farben</h2><span class="fk-hint">Semantische Tokens, keine Rohwerte in Komponenten</span></div>
                <div class="fk-card__body fk-stack" style="gap: 20px;">
                    <?php foreach ($fk_swatches as $group => $tokens) : ?>
                        <div class="fk-stack" style="gap: 8px;">
                            <span class="fk-eyebrow"><?php echo esc_html($group); ?></span>
                            <div class="fk-grid" style="grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px;">
                                <?php foreach ($tokens as $token => $label) : ?>
                                    <div class="fk-stack" style="gap: 6px;">
                                        <span style="display:block; height:44px; border:1px solid var(--fk-color-border); border-radius:var(--fk-radius-md); background:var(<?php echo esc_attr($token); ?>);"></span>
                                        <span style="font-size: var(--fk-text-sm); font-weight: 500;"><?php echo esc_html($label); ?></span>
                                        <code class="fk-mono fk-muted"><?php echo esc_html($token); ?></code>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <div class="fk-grid" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr)); gap: 24px;">
                <section class="fk-card">
                    <div class="fk-card__header"><h2 class="fk-heading">Schrift</h2></div>
                    <div class="fk-card__body fk-stack">
                        <span class="fk-title">Titel 23 · Neue Anfragen</span>
                        <span class="fk-heading">Überschrift 14 · Verlauf</span>
                        <p>Fließtext 13 · Vielen Dank für Ihre Nachricht. Wir melden uns innerhalb von zwei Werktagen.</p>
                        <p class="fk-muted" style="font-size: var(--fk-text-sm);">Gedämpft 13 · Eingegangen am 12.12.2026 um 09:14</p>
                        <span class="fk-eyebrow">Eyebrow 12 · Abteilung</span>
                    </div>
                </section>

                <section class="fk-card">
                    <div class="fk-card__header"><h2 class="fk-heading">Schaltflächen</h2></div>
                    <div class="fk-card__body fk-stack">
                        <div class="fk-row">
                            <button type="button" class="fk-button fk-button--primary">Antwort senden</button>
                            <button type="button" class="fk-button">Zuweisen</button>
                            <button type="button" class="fk-button fk-button--ghost">Abbrechen</button>
                            <button type="button" class="fk-button fk-button--danger">In Papierkorb</button>
                        </div>
                        <div class="fk-row">
                            <button type="button" class="fk-button fk-button--primary fk-button--sm">Klein</button>
                            <button type="button" class="fk-button fk-button--sm">Archivieren</button>
                            <button type="button" class="fk-button fk-button--icon" aria-label="Weitere Aktionen"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></button>
                            <button type="button" class="fk-button" disabled>Deaktiviert</button>
                        </div>
                        <p class="fk-hint">Pro Ansicht genau eine primäre Schaltfläche. Rot nur für endgültige oder riskante Aktionen.</p>
                    </div>
                </section>
            </div>

            <section class="fk-card">
                <div class="fk-card__header"><h2 class="fk-heading">Status, Priorität, Kennzeichen</h2></div>
                <div class="fk-card__body fk-stack">
                    <div class="fk-row">
                        <?php foreach ($fk_statuses as $key => $label) : ?>
                            <span class="fk-badge fk-badge--dot fk-status--<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="fk-row" style="gap: 20px;">
                        <?php foreach ($fk_priorities as $key => $label) : ?>
                            <span class="fk-priority fk-priority--<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="fk-row">
                        <span class="fk-badge">Jugendfeuerwehr</span>
                        <span class="fk-badge fk-badge--info">E-Mail</span>
                        <span class="fk-badge fk-badge--success">SLA eingehalten</span>
                        <span class="fk-badge fk-badge--warning">SLA in 2 Std.</span>
                        <span class="fk-badge fk-badge--danger">SLA überschritten</span>
                        <span class="fk-avatar">EM</span>
                        <span class="fk-avatar fk-avatar--lg">MW</span>
                        <span class="fk-kbd">J</span><span class="fk-kbd">K</span><span class="fk-kbd">R</span>
                    </div>
                </div>
            </section>

            <section class="fk-card">
                <div class="fk-card__header"><h2 class="fk-heading">Kennzahlen</h2><span class="fk-hint">Beispielwerte</span></div>
                <div class="fk-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0;">
                    <div class="fk-stat"><span class="fk-stat__label">Offene Anfragen</span><span class="fk-stat__value">24</span><span class="fk-stat__delta fk-stat__delta--up">+6 seit gestern</span></div>
                    <div class="fk-stat"><span class="fk-stat__label">Nicht zugewiesen</span><span class="fk-stat__value">5</span><span class="fk-stat__delta">2 älter als 24 Std.</span></div>
                    <div class="fk-stat"><span class="fk-stat__label">Erste Antwort (Median)</span><span class="fk-stat__value">3,4 Std.</span><span class="fk-stat__delta fk-stat__delta--down">−1,1 Std. ggü. Vormonat</span></div>
                    <div class="fk-stat"><span class="fk-stat__label">SLA überschritten</span><span class="fk-stat__value">2</span><span class="fk-stat__delta">diese Woche</span></div>
                </div>
            </section>

            <div class="fk-grid" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr)); gap: 24px;">
                <section class="fk-card" style="overflow: hidden;">
                    <div class="fk-card__header" style="padding-bottom: 0; border-bottom: 0;">
                        <div class="fk-tabs" role="tablist" aria-label="Ansichten" style="width: 100%;">
                            <button type="button" class="fk-tab is-active" role="tab" aria-selected="true">Meine <span class="fk-count">8</span></button>
                            <button type="button" class="fk-tab" role="tab" aria-selected="false">Nicht zugewiesen <span class="fk-count">5</span></button>
                            <button type="button" class="fk-tab" role="tab" aria-selected="false">Alle offenen <span class="fk-count">24</span></button>
                        </div>
                    </div>
                    <div>
                        <?php foreach ($fk_tickets as $ticket) : ?>
                            <div class="fk-ticket-row<?php echo $ticket['unread'] ? ' is-unread' : ''; ?>"<?php echo $ticket['current'] ? ' aria-current="true"' : ''; ?>>
                                <span class="fk-avatar"><?php echo esc_html(mb_substr($ticket['from'], 0, 1) . mb_substr((string) strrchr($ticket['from'], ' '), 1, 1)); ?></span>
                                <span class="fk-ticket-row__subject"><?php echo esc_html($ticket['subject']); ?></span>
                                <span class="fk-ticket-row__time"><?php echo esc_html($ticket['time']); ?></span>
                                <span class="fk-ticket-row__meta">
                                    <span class="fk-mono">#<?php echo esc_html($ticket['code']); ?></span>
                                    <span><?php echo esc_html($ticket['from']); ?> · <?php echo esc_html($ticket['dept']); ?></span>
                                    <span class="fk-badge fk-status--<?php echo esc_attr($ticket['status']); ?>"><?php echo esc_html($fk_statuses[$ticket['status']]); ?></span>
                                    <span class="fk-priority fk-priority--<?php echo esc_attr($ticket['priority']); ?>"><?php echo esc_html($fk_priorities[$ticket['priority']]); ?></span>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="fk-card">
                    <div class="fk-card__header"><h2 class="fk-heading">Verlauf</h2><span class="fk-badge fk-badge--dot fk-status--open">Offen</span></div>
                    <div class="fk-card__body fk-stack">
                        <article class="fk-message">
                            <div class="fk-message__head"><span class="fk-avatar">AB</span><strong>Anna Beispiel</strong><span class="fk-muted">· 09:14</span></div>
                            <p class="fk-message__body">Guten Tag, mein Sohn (11) möchte gern bei der Jugendfeuerwehr mitmachen. Wann finden die Übungsabende statt?</p>
                        </article>
                        <div class="fk-event">Erika Muster hat die Anfrage übernommen · 09:20</div>
                        <article class="fk-message fk-message--note">
                            <div class="fk-message__head"><span class="fk-avatar">EM</span><strong>Interne Notiz</strong><span class="fk-muted">· 09:21</span></div>
                            <p class="fk-message__body">Jugendwart ist bis Freitag im Urlaub, Rückmeldung danach.</p>
                        </article>
                        <article class="fk-message fk-message--outbound">
                            <div class="fk-message__head"><span class="fk-avatar">EM</span><strong>Erika Muster</strong><span class="fk-muted">· 09:25</span></div>
                            <p class="fk-message__body">Hallo Frau Beispiel, vielen Dank! Die Übungen sind jeden Dienstag um 18 Uhr.</p>
                        </article>
                    </div>
                </section>
            </div>

            <div class="fk-grid" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr)); gap: 24px;">
                <section class="fk-card">
                    <div class="fk-card__header"><h2 class="fk-heading">Formularfelder</h2></div>
                    <div class="fk-card__body fk-stack" style="gap: 16px;">
                        <div class="fk-search"><span class="dashicons dashicons-search" aria-hidden="true"></span><input class="fk-input" type="search" placeholder="Anfragen durchsuchen" aria-label="Anfragen durchsuchen"></div>
                        <div class="fk-field"><label class="fk-label" for="fk-demo-assignee">Zuständig</label><select class="fk-select" id="fk-demo-assignee"><option>Erika Muster</option><option>Max Wehr</option></select></div>
                        <div class="fk-field"><label class="fk-label" for="fk-demo-reply">Antwort</label><textarea class="fk-textarea" id="fk-demo-reply" placeholder="Antwort an Anna Beispiel schreiben"></textarea><span class="fk-hint">Wird per E-Mail gesendet. Strg + Enter zum Senden.</span></div>
                        <div class="fk-field"><label class="fk-label" for="fk-demo-email">E-Mail</label><input class="fk-input" id="fk-demo-email" type="email" value="anna@" aria-invalid="true" aria-describedby="fk-demo-email-error"><span class="fk-error" id="fk-demo-email-error">Bitte eine vollständige E-Mail-Adresse eingeben.</span></div>
                        <label class="fk-checkbox"><input type="checkbox" checked> Nach dem Senden als erledigt markieren</label>
                    </div>
                </section>

                <section class="fk-card">
                    <div class="fk-card__header"><h2 class="fk-heading">Rückmeldungen & Zustände</h2></div>
                    <div class="fk-card__body fk-stack" style="gap: 12px;">
                        <div class="fk-notice fk-notice--info">Neue Anfragen werden alle 5 Minuten aus dem Postfach geholt.</div>
                        <div class="fk-notice fk-notice--success">Antwort an anna@example.org gesendet.</div>
                        <div class="fk-notice fk-notice--warning">Das IMAP-Postfach hat seit 2 Stunden nicht geantwortet.</div>
                        <div class="fk-notice fk-notice--danger">Versand fehlgeschlagen: SMTP-Server nicht erreichbar.</div>
                        <div class="fk-toast" role="status">3 Anfragen archiviert <button type="button" class="fk-button fk-button--ghost fk-button--sm">Rückgängig</button></div>
                        <div class="fk-stack" style="gap: 8px;"><span class="fk-skeleton" style="width: 70%;"></span><span class="fk-skeleton" style="width: 45%;"></span></div>
                        <div class="fk-empty" style="padding: 24px;"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span class="fk-empty__title">Alles erledigt</span><span>Keine offenen Anfragen in dieser Ansicht.</span></div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</div>
