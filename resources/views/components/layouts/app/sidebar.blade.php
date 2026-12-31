<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="layout sidebar min-h-screen bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300">
        <x-sidebar sticky stashable class="border-r border-gray-200 bg-gray-50 dark:border-gray-700 dark:bg-gray-900">
            <x-sidebar.toggle class="lg:hidden w-10 p-0">
                <x-phosphor-x aria-hidden="true" width="20" height="20" />
            </x-sidebar.toggle>

            <a href="{{ route('dashboard') }}" class="mr-5 flex items-center space-x-2">
                <x-app-logo />
            </a>

            <x-navlist>
                <x-navlist.group :heading="__('Platform')">
                    <x-navlist.item before="phosphor-house-line" :href="route('dashboard')" :current="request()->routeIs('dashboard')">
                        {{ __('Dashboard') }}
                    </x-navlist.item>
                    <x-navlist.item before="phosphor-chart-line" :href="route('markets.index')" :current="request()->routeIs('markets.*')">
                        {{ __('Markets') }}
                    </x-navlist.item>
                    @if (Route::has('subscription.index'))
                        <x-navlist.item before="phosphor-credit-card" :href="route('subscription.index')" :current="request()->routeIs('subscription.*')">
                            {{ __('Subscription') }}
                        </x-navlist.item>
                    @endif
                </x-navlist.group>
                @can('train-intelligence')
                    <x-navlist.item before="phosphor-chart-bar" :href="route('human-training.evaluations.index')" :current="request()->routeIs('human-training.evaluations.*')">
                        {{ __('Model evaluations') }}
                    </x-navlist.item>
                    <x-navlist.item before="phosphor-chart-line" :href="route('human-training.index')" :current="request()->routeIs('human-training.*')">
                        {{ __('Human training') }}
                    </x-navlist.item>
                @endcan
                @can('manage-server')
                    <x-navlist.group :heading="__('Server owner')">
                        <x-navlist.item before="phosphor-house-line" :href="route('owner.overview')" :current="request()->routeIs('owner.overview')">
                            {{ __('Overview') }}
                        </x-navlist.item>
                        @if (Route::has('owner.server-settings'))
                            <x-navlist.item before="phosphor-gear-fine" :href="route('owner.server-settings')" :current="request()->routeIs('owner.server-settings', 'owner.server-settings.*')">
                                {{ __('Settings') }}
                            </x-navlist.item>
                        @endif
                        @if (Route::has('owner.commercial.index'))
                            <x-navlist.item before="phosphor-storefront" :href="route('owner.commercial.index')" :current="request()->routeIs('owner.commercial.*')">
                                {{ __('Commercial') }}
                            </x-navlist.item>
                        @endif
                        <x-navlist.item before="phosphor-chart-line" :href="route('owner.access')" :current="request()->routeIs('owner.access')">
                            {{ __('Access statistics') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-archive" :href="route('owner.archives')" :current="request()->routeIs('owner.archives*')">
                            {{ __('Archives') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-link" :href="route('owner.coingecko-mappings.index')" :current="request()->routeIs('owner.coingecko-mappings.*')">
                            {{ __('CoinGecko mappings') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-calendar-check" :href="route('owner.events')" :current="request()->routeIs('owner.events*')">
                            {{ __('Event review') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-chart-bar" :href="route('owner.evaluations.index')" :current="request()->routeIs('owner.evaluations.*')">
                            {{ __('Model evaluations') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-brain" :href="route('owner.intelligence')" :current="request()->routeIs('owner.intelligence*')">
                            {{ __('Intelligence') }}
                        </x-navlist.item>
                        @if (Route::has('owner.news'))
                            <x-navlist.item before="phosphor-newspaper" :href="route('owner.news')" :current="request()->routeIs('owner.news', 'owner.news.*')">
                                {{ __('News Intelligence') }}
                            </x-navlist.item>
                        @endif
                        <x-navlist.item before="phosphor-chart-bar" :href="route('owner.tournaments.index')" :current="request()->routeIs('owner.tournaments.*')">
                            {{ __('Tournaments') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-stack" :href="route('owner.queue-backlog')" :current="request()->routeIs('owner.queue-backlog', 'owner.failed-jobs.*')">
                            {{ __('Queue backlog') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-chart-line" :href="route('owner.status')" :current="request()->routeIs('owner.status*')">
                            {{ __('Status') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-credit-card" :href="route('owner.subscriptions')" :current="request()->routeIs('owner.subscriptions', 'owner.markets.*', 'owner.history-recovery.*')">
                            {{ __('Subscriptions') }}
                        </x-navlist.item>
                        <x-navlist.item before="phosphor-users" :href="route('owner.users')" :current="request()->routeIs('owner.users*')">
                            {{ __('Users') }}
                        </x-navlist.item>
                    </x-navlist.group>
                @endcan
            </x-navlist>

            <x-spacer />

            <x-navlist>
                <x-navlist.item before="phosphor-git-pull-request" :href="config('app.repository_url')" target="_blank">
                {{ __('Repository') }}
                </x-navlist.item>
            </x-navlist>

            <x-popover align="bottom" justify="left">
                <button type="button" class="w-full group flex items-center rounded-lg p-1 hover:bg-gray-800/5 dark:hover:bg-white/10">
                    <span class="shrink-0 size-8 bg-gray-200 rounded-sm overflow-hidden dark:bg-gray-700">
                        <span class="w-full h-full flex items-center justify-center text-sm">
                            {{ auth()->user()->initials() }}
                        </span>
                    </span>
                    <span class="ml-2 text-sm text-gray-500 dark:text-white/80 group-hover:text-gray-800 dark:group-hover:text-white font-medium truncate">
                        {{ auth()->user()->name }}
                    </span>
                    <span class="shrink-0 ml-auto size-8 flex justify-center items-center">
                        <x-phosphor-caret-up-down aria-hidden="true" width="16" height="16" class="text-gray-400 dark:text-white/80 group-hover:text-gray-800 dark:group-hover:text-white" />
                    </span>
                </button>
                <x-slot:menu class="w-max">
                    <div class="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                        <span class="relative flex h-8 w-8 shrink-0 overflow-hidden rounded-lg">
                            <span class="flex h-full w-full items-center justify-center rounded-lg bg-gray-200 text-black dark:bg-gray-700 dark:text-white">
                                {{ auth()->user()->initials() }}
                            </span>
                        </span>

                        <div class="grid flex-1 text-left text-sm leading-tight">
                            <span class="truncate font-semibold">{{ auth()->user()->name }}</span>
                            <span class="truncate text-xs">{{ auth()->user()->email }}</span>
                        </div>
                    </div>
                    <x-popover.separator />
                    <x-popover.item before="phosphor-gear-fine" href="/settings/profile">{{ __('Settings') }}</x-popover.item>
                    <x-popover.separator />
                    <x-form method="post" action="{{ route('logout') }}" class="w-full flex">
                        <x-popover.item before="phosphor-sign-out">{{ __('Log Out') }}</x-popover.item>
                    </x-form>
                </x-slot:menu>
            </x-popover>
        </x-sidebar>

        <!-- Mobile User Menu -->
        <x-header class="lg:hidden">
            <x-container class="min-h-14 flex items-center">
                <x-sidebar.toggle class="lg:hidden w-10 p-0">
                    <x-phosphor-list aria-hidden="true" width="20" height="20" />
                </x-sidebar.toggle>

                <x-spacer />

                <x-popover align="top" justify="right">
                    <button type="button" class="w-full group flex items-center rounded-lg p-1 hover:bg-gray-800/5 dark:hover:bg-white/10">
                        <span class="shrink-0 size-8 bg-gray-200 rounded-sm overflow-hidden dark:bg-gray-700">
                            <span class="w-full h-full flex items-center justify-center text-sm">
                                {{ auth()->user()->initials() }}
                            </span>
                        </span>
                        <span class="shrink-0 ml-auto size-8 flex justify-center items-center">
                            <x-phosphor-caret-down width="16" height="16" class="text-gray-400 dark:text-white/80 group-hover:text-gray-800 dark:group-hover:text-white" />
                        </span>
                    </button>
                    <x-slot:menu>
                        <div class="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                            <span class="relative flex h-8 w-8 shrink-0 overflow-hidden rounded-lg">
                                <span class="flex h-full w-full items-center justify-center rounded-lg bg-gray-200 text-black dark:bg-gray-700 dark:text-white">
                                    {{ auth()->user()->initials() }}
                                </span>
                            </span>
                            <div class="grid flex-1 text-left text-sm leading-tight">
                                <span class="truncate font-semibold">{{ auth()->user()->name }}</span>
                                <span class="truncate text-xs">{{ auth()->user()->email }}</span>
                            </div>
                        </div>
                        <x-popover.separator />
                        <x-popover.item before="phosphor-gear-fine" href="/settings/profile">{{ __('Settings') }}</x-popover.item>
                        <x-popover.separator />
                        <x-form method="post" action="{{ route('logout') }}" class="w-full flex">
                            <x-popover.item before="phosphor-sign-out">{{ __('Log Out') }}</x-popover.item>
                        </x-form>
                    </x-slot:menu>
                </x-popover>
            </x-container>
        </x-header>

        {{ $slot }}

    </body>
</html>
