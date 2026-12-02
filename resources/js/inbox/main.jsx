import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { createBrowserRouter, RouterProvider } from 'react-router';
import Login from './Login.jsx';
import Shell from './Shell.jsx';
import Thread from './Thread.jsx';
import Voicemails from './Voicemails.jsx';
import Alerts from './Alerts.jsx';
import Dialer from './Calling.jsx';
import EmptyPane from './EmptyPane.jsx';
import Account from './Account.jsx';
import MissedCalls from './MissedCalls.jsx';

const router = createBrowserRouter([
    { path: '/app/login', element: <Login /> },
    {
        path: '/app',
        element: <Shell />,
        children: [
            { index: true, element: <EmptyPane /> },
            { path: 'c/:conversationId', element: <Thread /> },
            { path: 'voicemails', element: <Voicemails /> },
            { path: 'alerts', element: <Alerts /> },
            { path: 'call', element: <Dialer /> },
            { path: 'me', element: <Account /> },
            { path: 'missed', element: <MissedCalls /> },
        ],
    },
    { path: '*', element: <Login /> },
]);

if ('serviceWorker' in navigator) {
    const workerUrl = document.querySelector('meta[name="service-worker"]')?.content || '/sw.js';
    navigator.serviceWorker.register(workerUrl, { scope: '/app' }).catch(() => {});

    // Tapping an alert while the app is already open: go to that conversation without reloading.
    navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data?.type === 'open' && typeof event.data.url === 'string' && event.data.url.startsWith('/app')) {
            router.navigate(event.data.url);
        }
    });
}

createRoot(document.getElementById('root')).render(
    <StrictMode>
        <RouterProvider router={router} />
    </StrictMode>,
);
