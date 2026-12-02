import { AppMark } from './icons.jsx';

export default function EmptyPane() {
    return (
        <div className="hidden h-full flex-1 flex-col items-center justify-center gap-4 bg-mist text-center md:flex">
            <AppMark className="h-14 w-14 opacity-90" />
            <p className="max-w-xs text-[15px] text-muted">Pick a conversation on the left, or start a new call.</p>
        </div>
    );
}
