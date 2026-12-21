importScripts('https://www.gstatic.com/firebasejs/9.0.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/9.0.0/firebase-messaging-compat.js');

// Configure with Fincura's Firebase Web SDK credentials before production deployment.
firebase.initializeApp({
    apiKey: "YOUR_FIREBASE_WEB_API_KEY",
    authDomain: "fincura.firebaseapp.com",
    projectId: "fincura",
    storageBucket: "fincura.firebasestorage.app",
    messagingSenderId: "YOUR_FIREBASE_SENDER_ID",
    appId: "YOUR_FIREBASE_APP_ID"
});

const messaging = firebase.messaging();

messaging.onBackgroundMessage((payload) => {
    const { title, body, icon } = payload.notification || {};

    self.registration.showNotification(title || 'Fincura', {
        body: body || '',
        icon: icon || '/favicon.ico'
    });
});
