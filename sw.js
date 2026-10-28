self.addEventListener('install', function (event) {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        self.clients.claim()
    );
});

self.addEventListener('push', function (event) {

    let data = {};

    try {
        data = event.data
            ? event.data.json()
            : {};
    } catch (error) {
        data = {
            title: 'AI University Timetable',
            body: event.data
                ? event.data.text()
                : 'You have a new timetable notification.'
        };
    }

    const title =
        data.title ||
        'AI University Timetable';

    /*
     * Supports both:
     * data.body
     * data.message
     */
    const body =
        data.body ||
        data.message ||
        'You have a new timetable notification.';

    const notificationOptions = {

        body: body,

        icon:
            data.icon ||
            '/university_timetable/assets/img/icon-192.png',

        badge:
            data.badge ||
            '/university_timetable/assets/img/icon-192.png',

        /*
         * Unique tag for each lecture reminder.
         * Prevents unrelated notifications from replacing each other.
         */
        tag:
            data.tag ||
            'ai-timetable-notification',

        /*
         * Ask the browser to alert again when a notification
         * with the same tag is shown again.
         */
        renotify: true,

        /*
         * Do not request a silent notification.
         * Actual sound is still controlled by Android/Chrome
         * notification settings.
         */
        silent: false,

        /*
         * Vibration pattern for supported phones.
         */
        vibrate: [
            250,
            120,
            250
        ],

        /*
         * Notification timestamp.
         */
        timestamp:
            data.timestamp
                ? Date.parse(data.timestamp)
                : Date.now(),

        data: {

            url:
                data.url ||
                '/university_timetable/teacher_dashboard.php',

            timetable_id:
                data.timetable_id || null,

            lecture_date:
                data.lecture_date || null,

            lecture_slot:
                data.lecture_slot || null,

            starts_at:
                data.starts_at || null,

            subject:
                data.subject || null,

            resource:
                data.resource || null

        }
    };

    event.waitUntil(
        self.registration.showNotification(
            title,
            notificationOptions
        )
    );
});


self.addEventListener(
    'notificationclick',
    function (event) {

        event.notification.close();

        const targetUrl =
            event.notification.data &&
            event.notification.data.url
                ? event.notification.data.url
                : '/university_timetable/teacher_dashboard.php';

        event.waitUntil(

            self.clients
                .matchAll({
                    type: 'window',
                    includeUncontrolled: true
                })
                .then(function (clientList) {

                    /*
                     * Use an already-open timetable tab if possible.
                     */
                    for (const client of clientList) {

                        if (
                            'focus' in client &&
                            client.url.includes(
                                '/university_timetable/'
                            )
                        ) {

                            if (
                                'navigate' in client &&
                                client.url !== targetUrl
                            ) {
                                client.navigate(targetUrl);
                            }

                            return client.focus();
                        }
                    }

                    /*
                     * Otherwise open the dashboard.
                     */
                    if (
                        self.clients.openWindow
                    ) {
                        return self.clients.openWindow(
                            targetUrl
                        );
                    }

                    return null;
                })
        );
    }
);


/*
|--------------------------------------------------------------------------
| Optional test notification
|--------------------------------------------------------------------------
| This allows the dashboard to request a local service-worker
| notification for testing.
*/
self.addEventListener(
    'message',
    function (event) {

        if (
            !event.data ||
            event.data.type !==
                'SHOW_TEST_NOTIFICATION'
        ) {
            return;
        }

        const title =
            event.data.title ||
            'AI University Timetable';

        const body =
            event.data.body ||
            'Test timetable notification';

        event.waitUntil(
            self.registration.showNotification(
                title,
                {
                    body: body,

                    icon:
                        '/university_timetable/assets/img/icon-192.png',

                    badge:
                        '/university_timetable/assets/img/icon-192.png',

                    tag:
                        'test-timetable-notification',

                    renotify: true,

                    silent: false,

                    vibrate: [
                        250,
                        120,
                        250
                    ],

                    data: {
                        url:
                            '/university_timetable/teacher_dashboard.php'
                    }
                }
            )
        );
    }
);