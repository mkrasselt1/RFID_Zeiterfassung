<?php

namespace App\Services;

use App\Models\Setting;
use App\Services\CalendarSync\CalendarSyncTokenExpired;
use Exception;

/**
 * Port of the legacy GoogleCalendarApi (rfidattendance/google-calendar-api.php).
 * Behaviour and Google endpoints are unchanged; OAuth config now lives in the
 * `settings` table ("google" key) instead of a rewritten config.php.
 *
 * Build via make() and call persist() after operations so a refreshed access
 * token is saved back, mirroring the legacy file_put_contents(config.php) step.
 */
class GoogleCalendarApi
{
    protected string $clientId = '';
    protected string $clientSecret = '';
    protected array $options = [];

    protected string $refreshToken = '';
    protected string $accessToken = '';
    protected int $expiration = 0;
    public bool $tokenUpdated = false;

    public function __construct(string $clientId, string $clientSecret, array $options)
    {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->options = $options;
        if (count($options)) {
            $this->setRefreshToken(
                $options['accessToken'] ?? '',
                $options['refreshToken'] ?? '',
                $options['expiration'] ?? 0,
            );
        }
    }

    /** Build the API from the stored "google" setting. */
    public static function make(): self
    {
        $google = Setting::get('google', []);

        return new self(
            $google['clientId'] ?? '',
            $google['clientSecret'] ?? '',
            $google,
        );
    }

    /** Persist refreshed tokens back to settings (replaces config.php rewrite). */
    public function persist(): void
    {
        if ($this->tokenUpdated) {
            Setting::put('google', $this->getConfig());
            $this->tokenUpdated = false;
        }
    }

    private function curl(string $url, string $curlPost, int &$returnCode, string $requestType = ''): null|array|int|object|string
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        if (! empty($curlPost)) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $curlPost);
        }
        if (! empty($requestType)) {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $requestType);
        }
        if (! empty($this->accessToken)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $this->accessToken]);
        }
        $data = curl_exec($ch);
        $returnCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (json_decode($data)) {
            $data = json_decode($data, true);
        }

        return $data;
    }

    public function getOAuthUrl(): string
    {
        return 'https://accounts.google.com/o/oauth2/auth?' .
            'client_id=' . $this->clientId .
            '&access_type=' . 'offline' .
            '&prompt=' . 'consent' .
            '&scope=' . urlencode('https://www.googleapis.com/auth/calendar') .
            '&redirect_uri=' . urlencode($this->options['redirectUrl'] ?? '') .
            '&response_type=' . 'code';
    }

    public function setRefreshToken($accessToken, $refreshToken, $expiration): void
    {
        $this->refreshToken = $refreshToken;
        $this->expiration = $expiration;
        $this->accessToken = $accessToken;
    }

    public function refreshAccessToken(): void
    {
        if (time() >= ($this->expiration - 100)) {
            $data = $this->GetRefreshAccessToken();
            $this->accessToken = $data['access_token'];
            $this->expiration = time() + ($data['expires_in'] ?? 100);
            $this->tokenUpdated = true;
        }
    }

    public function getConfig(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientSecret' => $this->clientSecret,
            'redirectUrl' => $this->options['redirectUrl'] ?? '',
            'accessToken' => $this->accessToken,
            'refreshToken' => $this->refreshToken,
            'expiration' => $this->expiration,
        ];
    }

    public function GetAccessToken($code)
    {
        $http_code = 0;
        $this->accessToken = '';
        $data = $this->curl(
            'https://accounts.google.com/o/oauth2/token',
            'client_id=' . $this->clientId .
                '&redirect_uri=' . ($this->options['redirectUrl'] ?? '') .
                '&client_secret=' . $this->clientSecret .
                '&code=' . $code .
                '&grant_type=authorization_code',
            $http_code,
        );
        if ($http_code != 200) {
            throw new Exception('Error : Failed to receive access token');
        }
        $this->expiration = time() + $data['expires_in'];
        $this->accessToken = $data['access_token'];

        if (isset($data['refresh_token']) && $data['refresh_token'] != $this->refreshToken) {
            $this->refreshToken = $data['refresh_token'];
        }
        $this->tokenUpdated = true;

        return $data;
    }

    public function GetRefreshAccessToken()
    {
        $http_code = 0;
        $this->accessToken = '';
        $data = $this->curl(
            'https://accounts.google.com/o/oauth2/token',
            http_build_query([
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'refresh_token' => $this->refreshToken,
                'grant_type' => 'refresh_token',
            ]),
            $http_code,
        );
        if ($http_code != 200) {
            throw new Exception('Error : Failed to refresh access token');
        }

        return $data;
    }

    public function GetUserCalendarTimezone()
    {
        $this->refreshAccessToken();
        $http_code = 0;
        $data = $this->curl(
            'https://www.googleapis.com/calendar/v3/users/me/settings/timezone',
            '',
            $http_code,
        );
        if ($http_code != 200) {
            throw new Exception('Error : Failed to get timezone');
        }

        return $data['value'];
    }

    public function GetCalendarsList()
    {
        if (empty($this->clientId) && empty($this->refreshToken)) {
            return [];
        }
        try {
            $this->refreshAccessToken();
        } catch (Exception $e) {
            return [];
        }
        $http_code = 0;
        $data = $this->curl(
            'https://www.googleapis.com/calendar/v3/users/me/calendarList?' . http_build_query([
                'fields' => 'items(id,summary,timeZone)',
                'minAccessRole' => 'owner',
            ]),
            '',
            $http_code,
        );
        if ($http_code != 200) {
            throw new Exception('Error : Failed to get calendars list');
        }

        return $data['items'];
    }

    /**
     * Termine eines Kalenders lesen — die Gegenrichtung, die bisher fehlte.
     *
     * Bis hierhin war die Anbindung eine Einbahnstraße: anlegen, verlängern,
     * löschen. Was im Kalender selbst geschah, kam nie zurück. Ohne Lesen gibt
     * es keinen Abgleich, nur Hoffnung.
     *
     * Zwei Betriebsarten, beide von Google vorgesehen:
     *
     * - Zeitfenster (`timeMin`/`timeMax`): der volle Stand eines Zeitraums.
     *   Das ist, was eine Gegenüberstellung braucht — sie will den ganzen
     *   Zeitraum sehen, nicht nur das zuletzt Bewegte.
     * - Fortschreibung (`syncToken`): nur was sich seit dem letzten Lauf
     *   geändert hat. Billig, aber unvollständig; Google beantwortet einen
     *   abgelaufenen Token mit 410, dann muss das Fenster neu gelesen werden.
     *
     * `updatedMin` liegt dazwischen: Zeitfenster, aber nur dessen seit einem
     * Stichtag geänderte Termine.
     *
     * `showDeleted` holt abgesagte Termine mit (`status = cancelled`). Ohne das
     * wäre ein gelöschter Termin von einem verschobenen nicht zu unterscheiden
     * — beide fehlten schlicht.
     *
     * `singleEvents` löst Serien in ihre Einzeltermine auf, denn verglichen
     * wird mit einzelnen Stempelungen, nicht mit einer Regel.
     *
     * Die Antwort wird roh durchgereicht (`items`, `nextPageToken`,
     * `nextSyncToken`); das Blättern erledigt der Aufrufer, damit er sein
     * Zeitbudget im Griff behält.
     */
    public function ListCalendarEvents(
        string $calendarId,
        ?string $timeMin = null,
        ?string $timeMax = null,
        ?string $updatedMin = null,
        ?string $pageToken = null,
        ?string $syncToken = null,
        bool $showDeleted = true,
        int $maxResults = 250,
    ): array {
        $this->refreshAccessToken();

        $query = array_filter([
            'maxResults' => $maxResults,
            'showDeleted' => $showDeleted ? 'true' : 'false',
            'pageToken' => $pageToken,
        ], fn ($value) => $value !== null);

        if ($syncToken !== null && $syncToken !== '') {
            // Google verbietet die Kombination: ein Sync-Token trägt das Fenster
            // des Laufs, aus dem es stammt, schon in sich.
            $query['syncToken'] = $syncToken;
        } else {
            $query['singleEvents'] = 'true';
            $query['orderBy'] = 'startTime';
            $query += array_filter([
                'timeMin' => $timeMin,
                'timeMax' => $timeMax,
                'updatedMin' => $updatedMin,
            ], fn ($value) => $value !== null);
        }

        $http_code = 0;
        $data = $this->curl(
            'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($calendarId) . '/events?'
                . http_build_query($query),
            '',
            $http_code,
        );

        // 410 heißt: der Sync-Token ist zu alt. Kein Fehler im Aufruf, sondern
        // die Aufforderung, das Fenster wieder voll zu lesen.
        if ($http_code === 410) {
            throw new CalendarSyncTokenExpired('Sync-Token abgelaufen — Zeitraum neu lesen');
        }
        if ($http_code != 200) {
            throw new Exception('Error : Failed to list events: ' . var_export($data, true));
        }

        return [
            'items' => $data['items'] ?? [],
            'nextPageToken' => $data['nextPageToken'] ?? null,
            'nextSyncToken' => $data['nextSyncToken'] ?? null,
        ];
    }

    /**
     * Einen einzelnen Termin holen — für Verweise, die ins Leere zeigen.
     *
     * Steht in einer Stempelung eine `calendarEventId`, die im gelesenen
     * Zeitfenster nicht auftaucht, sind zwei Dinge möglich: der Termin wurde
     * gelöscht, oder er wurde aus dem Fenster heraus verschoben. Ein Listen-
     * Aufruf kann das nicht unterscheiden, ein gezielter Abruf schon.
     *
     * `null` heißt „gibt es nicht mehr" (404); ein abgesagter Termin kommt mit
     * `status = cancelled` zurück.
     */
    public function GetCalendarEvent(string $calendarId, string $eventId): ?array
    {
        $this->refreshAccessToken();

        $http_code = 0;
        $data = $this->curl(
            'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($calendarId)
                . '/events/' . rawurlencode($eventId),
            '',
            $http_code,
        );

        if ($http_code === 404 || $http_code === 410) {
            return null;
        }
        if ($http_code != 200) {
            throw new Exception('Error : Failed to get event: ' . var_export($data, true));
        }

        return is_array($data) ? $data : null;
    }

    public function CreateCalendarEvent($calendarId, $summary, $allDay, $recurrence, $recurrenceEnd, $eventTime, $eventTimezone): ?string
    {
        try {
            $this->refreshAccessToken();
        } catch (Exception $e) {
            return null;
        }
        $curlPost = ['summary' => $summary];

        if ($allDay == 1) {
            $curlPost['start'] = ['date' => $eventTime['event_date']];
            $curlPost['end'] = ['date' => $eventTime['event_date']];
        } else {
            $curlPost['start'] = ['dateTime' => $eventTime['start_time'], 'timeZone' => $eventTimezone];
            $curlPost['end'] = ['dateTime' => $eventTime['end_time'], 'timeZone' => $eventTimezone];
        }

        if ($recurrence == 1) {
            $curlPost['recurrence'] = ['RRULE:FREQ=WEEKLY;UNTIL=' . str_replace('-', '', $recurrenceEnd) . ';'];
        }
        $http_code = 0;
        $data = $this->curl(
            'https://www.googleapis.com/calendar/v3/calendars/' . $calendarId . '/events',
            json_encode($curlPost),
            $http_code,
        );
        if ($http_code != 200) {
            throw new Exception('Error : Failed to create event:' . var_export($data, true));
        }

        return $data['id'];
    }

    public function UpdateCalendarEvent($eventId, $calendarId, $summary, $allDay, $eventTime, $eventTimezone)
    {
        try {
            $this->refreshAccessToken();
        } catch (Exception $e) {
            return;
        }
        $curlPost = ['summary' => $summary];
        if ($allDay == 1) {
            $curlPost['start'] = ['date' => $eventTime['event_date']];
            $curlPost['end'] = ['date' => $eventTime['event_date']];
        } else {
            $curlPost['start'] = ['dateTime' => $eventTime['start_time'], 'timeZone' => $eventTimezone];
            $curlPost['end'] = ['dateTime' => $eventTime['end_time'], 'timeZone' => $eventTimezone];
        }
        $http_code = 0;
        $data = $this->curl(
            'https://www.googleapis.com/calendar/v3/calendars/' . $calendarId . '/events/' . $eventId,
            json_encode($curlPost),
            $http_code,
            'PUT',
        );
        if ($http_code != 200) {
            throw new Exception('Error : Failed to update event');
        }

        return $data;
    }

    public function DeleteCalendarEvent($eventId, $calendarId)
    {
        $this->refreshAccessToken();
        $http_code = 0;
        $data = $this->curl(
            'https://www.googleapis.com/calendar/v3/calendars/' . $calendarId . '/events/' . $eventId,
            '',
            $http_code,
            'DELETE',
        );
        if ($http_code != 204) {
            throw new Exception('Error : Failed to delete event');
        }

        return $data;
    }
}
