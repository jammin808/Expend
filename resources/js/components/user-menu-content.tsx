import { askFirst, focusTarget, Refused, type SheetVisit } from '@/components/confirm-sheet';
import { DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { UserInfo } from '@/components/user-info';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { clearOnSignOut, onPhone, store } from '@/lib/quick';
import { type User } from '@/types';
import { Link, router } from '@inertiajs/react';
import { LogOut, Settings } from 'lucide-react';

interface UserMenuContentProps {
    user: User;
}

/**
 * Log out. With expenses still on this phone, a sheet asks first: send the ones that are ready now, keep them to send
 * after the next sign-in, or delete them from this phone (each then logs out), or Cancel to stay logged in. Ones that
 * need finishing first (a photo shared to Expend, one that needs you) can't be sent from here: the sheet says so and
 * offers to finish them. Either way the day's data kept for the quick add screen (your jobs and accounts) and its cached
 * copy are cleared, so the screen doesn't show them once you're signed out.
 */
async function logOut(focusBack: HTMLElement | null): Promise<void> {
    const c = await onPhone().catch(() => ({ waiting: 0, needs_you: 0, shared: 0 }));
    const ready = c.waiting;
    const unfinished = c.needs_you + c.shared;
    const waiting = ready + unfinished;
    const leave = async (deleteWaiting: boolean, on?: SheetVisit) => {
        await clearOnSignOut(deleteWaiting).catch(() => {});
        // Cancel pressed meanwhile: stay logged in.
        if (on && !on.stillWanted()) return;
        router.post(route('logout'), {}, on);
    };
    if (waiting === 0) return leave(false);
    const one = waiting === 1;
    const it = one ? 'it' : 'them';
    const send = {
        label:
            unfinished === 0
                ? `Send ${it} now, then log out`
                : ready === 1
                  ? 'Send the ready one now, then log out'
                  : `Send the ${ready} ready now, then log out`,
        send: async (_: string, on: SheetVisit) => {
            await store()
                ?.flush({ reset: true, from: 'logout' })
                .catch(() => null);
            if (!on.stillWanted()) return;
            // Not sent (no signal, or Expend didn't answer): it stays, and the sheet says so.
            const left = (await onPhone().catch(() => null))?.waiting ?? 0;
            if (left > 0) {
                throw new Refused(
                    left === 1
                        ? 'It couldn’t be sent just now (no signal?). It’s still on this phone: keep it for next time, or try again.'
                        : `${left} couldn’t be sent just now (no signal?). They’re still on this phone: keep them for next time, or try again.`,
                );
            }
            await leave(false, on);
        },
    };
    // Finished on the Add expense screen (a full page load, as the + button opens it): the sheet's entry in the history
    // comes off first, so Back from there comes back to this page.
    const finish = {
        label: unfinished === 1 ? 'Finish it first' : `Finish the ${unfinished} first`,
        send: async (_: string, on: SheetVisit) => {
            await on.leave();
            window.location.assign('/quick');
        },
    };
    const choices = [
        ...(ready > 0 ? [send] : []),
        ...(unfinished > 0 ? [finish] : []),
        { label: `Keep ${it} for next time and log out`, send: (_: string, on: SheetVisit) => leave(false, on) },
        { label: `Delete ${it} from this phone and log out`, destructive: true, send: (_: string, on: SheetVisit) => leave(true, on) },
    ];
    askFirst({
        focusBack,
        title: one ? '1 expense is still on this phone' : `${waiting} expenses are still on this phone`,
        description:
            unfinished === 0
                ? one
                    ? 'It hasn’t reached Expend yet.'
                    : 'They haven’t reached Expend yet.'
                : ready === 0
                  ? one
                      ? 'It needs finishing before it can be sent.'
                      : 'They need finishing before they can be sent.'
                  : `${ready} ${ready === 1 ? 'is' : 'are'} ready to send. ${unfinished} ${unfinished === 1 ? 'needs' : 'need'} finishing first, so ${unfinished === 1 ? 'it’s' : 'they’re'} kept for next time.`,
        confirm: choices[0].label,
        send: choices[0].send,
        more: choices.slice(1),
        cancel: 'Cancel, stay logged in',
    });
}

export function UserMenuContent({ user }: UserMenuContentProps) {
    const cleanup = useMobileNavigation();

    return (
        <>
            <DropdownMenuLabel className="p-0 font-normal">
                <div className="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                    <UserInfo user={user} showEmail={true} />
                </div>
            </DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
                <DropdownMenuItem asChild>
                    <Link className="block w-full" href={route('profile.edit')} as="button" prefetch onClick={cleanup}>
                        <Settings className="mr-2" />
                        Settings
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuGroup>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                onSelect={(e) => {
                    cleanup();
                    // The sheet opens after a wait, once the menu has gone: focus then goes back to the menu's button.
                    void logOut(focusTarget(e.currentTarget as Element));
                }}
            >
                <LogOut className="mr-2" />
                Log out
            </DropdownMenuItem>
        </>
    );
}
