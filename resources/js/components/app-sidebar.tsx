import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    ChartGantt,
    LayoutGrid,
    ListChecks,
    Sparkles,
    Trash2,
} from 'lucide-react';
import { QuickTask } from '@/components/tasks/quick-task';
import AppLogo from '@/components/app-logo';
import { SearchButton } from '@/components/command-palette';
import { NavMain } from '@/components/nav-main';
import { NotificationsButton } from '@/components/notifications-button';
import { NavProjects } from '@/components/nav-projects';
import { NavUser } from '@/components/nav-user';
import { TeamSwitcher } from '@/components/team-switcher';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { activity, ask, dashboard, myWork, timeline } from '@/routes';
import { index as trashIndex } from '@/routes/trash';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const page = usePage();
    const dashboardUrl = page.props.currentTeam
        ? dashboard(page.props.currentTeam.slug)
        : '/';

    const currentTeam = page.props.currentTeam;
    const mainNavItems: NavItem[] = [
        {
            title: 'Dashboard',
            href: dashboardUrl,
            icon: LayoutGrid,
        },
        ...(currentTeam && currentTeam.role !== 'client'
            ? [
                  {
                      title: 'My Work',
                      href: myWork(currentTeam.slug),
                      icon: ListChecks,
                  },
              ]
            : []),
        // The Ask module. Answers draw on everything a member can see, so
        // clients don't get it.
        ...(currentTeam?.features?.assistant && currentTeam.role !== 'client'
            ? [
                  {
                      title: 'Ask',
                      href: ask(currentTeam.slug),
                      icon: Sparkles,
                  },
              ]
            : []),
        // The workspace timeline is part of the Gantt module.
        ...(currentTeam?.features?.gantt
            ? [
                  {
                      title: 'Timeline',
                      href: timeline(currentTeam.slug),
                      icon: ChartGantt,
                  },
              ]
            : []),
        // Includes internal notes, so it's for the team only.
        ...(currentTeam && currentTeam.role !== 'client'
            ? [
                  {
                      title: 'Activity',
                      href: activity(currentTeam.slug),
                      icon: Activity,
                  },
              ]
            : []),
        // Clients can't delete anything, so they have no trash to look at.
        ...(currentTeam && currentTeam.role !== 'client'
            ? [
                  {
                      title: 'Trash',
                      href: trashIndex(currentTeam.slug),
                      icon: Trash2,
                  },
              ]
            : []),
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboardUrl} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <TeamSwitcher />
                    </SidebarMenuItem>
                </SidebarMenu>
                {currentTeam && (
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SearchButton />
                        </SidebarMenuItem>
                        {currentTeam.role !== 'client' &&
                            page.props.projects.length > 0 && (
                                <SidebarMenuItem>
                                    <QuickTask key={currentTeam.id} />
                                </SidebarMenuItem>
                            )}
                        <SidebarMenuItem>
                            <NotificationsButton />
                        </SidebarMenuItem>
                    </SidebarMenu>
                )}
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
                <NavProjects />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
