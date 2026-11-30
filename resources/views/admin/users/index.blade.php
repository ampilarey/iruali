@extends('layouts.admin')

@section('content')
<div class="min-h-screen bg-gray-100">
    <!-- Header -->
    <div class="bg-white shadow">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2 py-3 lg:py-4">
                <div class="flex items-center">
                    <h1 class="text-xl font-bold text-gray-900 lg:text-2xl">Manage Users</h1>
                </div>
                <div class="flex items-center space-x-4">
                </div>
            </div>
        </div>
    </div>

    <!-- Main Content -->
    <div class="max-w-7xl mx-auto px-3 py-4 sm:px-6 lg:px-8 lg:py-6">
        @if(session('success'))<div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>@endif
        @if(session('error'))<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>@endif
        <form method="GET" action="{{ route('admin.users') }}" class="mb-4 flex gap-2" role="search">
            <label for="user-search" class="sr-only">Search users</label>
            <input id="user-search" type="search" name="q" value="{{ $search ?? '' }}" placeholder="Name, email or phone" class="min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm">
            <button class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Search</button>
        </form>
        <div class="bg-white shadow rounded-lg">
            <div class="px-4 py-5 sm:p-6">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Email</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Roles</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Joined</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @forelse($users ?? [] as $user)
                            <tr>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="flex items-center">
                                        <div class="w-10 h-10 bg-gray-300 rounded-full flex items-center justify-center">
                                            <span class="text-sm font-medium text-gray-700">{{ substr($user->name, 0, 1) }}</span>
                                        </div>
                                        <div class="ml-4">
                                            @if(\App\Support\StaffAccess::can('admin.customers.show'))
                                                <a href="{{ route('admin.customers.show', $user) }}" class="text-sm font-medium text-primary-700 hover:underline">{{ $user->name }}</a>
                                            @else
                                                <div class="text-sm font-medium text-gray-900">{{ $user->name }}</div>
                                            @endif
                                            @if($user->phone)<div class="text-xs text-gray-500">{{ $user->phone }}</div>@endif
                                        </div>
                                    </div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm text-gray-900">{{ $user->email }}</div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="flex space-x-1">
                                        @foreach($user->roles ?? [] as $role)
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                                            {{ $role->display_name }}
                                        </span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $user->status === 'active' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                                        {{ ucfirst($user->status ?? 'inactive') }}
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    {{ $user->created_at->format('M d, Y') }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                    @if(\App\Support\StaffAccess::can('admin.users.role') && ! $user->hasRole('admin') && $user->id !== auth()->id())
                                        {{-- Staff role: support / finance / catalogue (config/staff.php says what each may open) --}}
                                        <form method="POST" action="{{ route('admin.users.role', $user) }}" class="flex items-center gap-2">
                                            @csrf
                                            @php $staffRole = \App\Support\StaffAccess::staffRoles($user)[0] ?? 'none'; @endphp
                                            <select name="role" class="min-h-11 rounded-lg border-gray-300 text-sm" aria-label="Staff role for {{ $user->name }}">
                                                <option value="none" @selected($staffRole === 'none')>Not staff</option>
                                                <option value="manager" @selected($staffRole === 'manager')>Manager</option>
                                                <option value="support" @selected($staffRole === 'support')>Support</option>
                                                <option value="finance" @selected($staffRole === 'finance')>Finance</option>
                                                <option value="catalogue" @selected($staffRole === 'catalogue')>Catalogue</option>
                                            </select>
                                            <button type="submit" class="inline-flex items-center min-h-11 px-2 text-indigo-600 hover:text-indigo-900">Save</button>
                                        </form>
                                    @elseif($user->hasRole('admin'))
                                        <span class="text-gray-400">Admin</span>
                                    @endif
                                    @if(\App\Support\StaffAccess::can('admin.users.two-factor') && $user->isStaff() && $user->id !== auth()->id())
                                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                                            @if($lockedUntil = \App\Support\StaffLockout::lockedUntil($user))
                                                <form method="POST" action="{{ route('admin.users.unlock', $user) }}">@csrf<button class="rounded border border-red-300 px-2 py-1 text-red-700 hover:bg-red-50" title="Locked until {{ $lockedUntil->format('H:i') }}">Unlock</button></form>
                                            @endif
                                            @if($user->isTwoFactorEnabled())
                                                <form method="POST" action="{{ route('admin.users.two-factor', $user) }}" onsubmit="return confirm('Turn off two-step sign-in for {{ e($user->name) }}? They set it up again at their next sign-in.')">@csrf @method('DELETE')<button class="rounded border border-gray-300 px-2 py-1 text-gray-700 hover:bg-gray-50">Reset two-step sign-in</button></form>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="6" class="px-6 py-4 text-center text-gray-500">{{ ($search ?? '') !== '' ? 'No users match that search.' : 'No users found' }}</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                
                @if(isset($users) && $users->hasPages())
                <div class="mt-4">
                    {{ $users->links() }}
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
