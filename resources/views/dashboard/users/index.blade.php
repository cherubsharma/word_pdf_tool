@extends('layouts.dashboard')

@section('title', 'User Management')
@section('topbar-title', 'User Management')
@section('nav-users-active', 'is-active')

@section('content')
    <div class="dash-header-row">
        <div class="dash-welcome">
            <h1>User Management</h1>
            <p>View, search, activate, and remove DocuLite accounts.</p>
        </div>
        <a class="dash-cta dash-create-btn" href="{{ route('owner.users.create') }}">
            <span aria-hidden="true">+</span> Create User
        </a>
    </div>

    {{-- ── Flash messages ─────────────────────────────────────────────── --}}
    @if (session('success'))
        <div class="dash-flash is-success">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="dash-flash is-error">{{ session('error') }}</div>
    @endif

    <section class="dash-panel">
        {{-- ── Search ─────────────────────────────────────────────────── --}}
        <form class="dash-search" method="GET" action="{{ route('owner.users.index') }}">
            <input
                class="dash-search-input"
                type="text"
                name="q"
                value="{{ $q }}"
                placeholder="Search by name or email"
                aria-label="Search users by name or email">
            <button class="dash-cta dash-search-btn" type="submit">Search</button>
            @if ($q !== '')
                <a class="dash-btn" href="{{ route('owner.users.index') }}">Clear</a>
            @endif
        </form>

        @if ($users->isEmpty())
            <div class="dash-empty">
                {{ $q !== '' ? 'No users match your search.' : 'No users found.' }}
            </div>
        @else
            <div class="dash-table-scroll">
                <table class="dash-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Registered</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($users as $u)
                            @php($roleName = $u->roles->pluck('name')->first())
                            @php($isSelf = $u->id === auth()->id())
                            <tr>
                                <td>{{ $u->name }}</td>
                                <td>{{ $u->email }}</td>
                                <td>
                                    <span class="dash-role-pill {{ $roleName === 'owner' ? 'is-owner' : 'is-user' }}">
                                        {{ ucfirst($roleName ?? '—') }}
                                    </span>
                                </td>
                                <td>{{ $u->created_at?->format('M j, Y g:i A') }}</td>
                                <td>
                                    <span class="dash-status-pill {{ $u->is_active ? 'is-active' : 'is-inactive' }}">
                                        {{ $u->is_active ? 'Active' : 'Inactive' }}
                                    </span>
                                </td>
                                <td>
                                    <div class="dash-actions">
                                        <a class="dash-btn" href="{{ route('owner.users.show', $u) }}">View</a>

                                        {{-- Edit is available for ordinary, non-self accounts only.
                                             Owner accounts and your own account are not editable here. --}}
                                        @unless ($isSelf || $roleName === 'owner')
                                            <a class="dash-btn" href="{{ route('owner.users.edit', $u) }}">Edit</a>
                                        @endunless

                                        @unless ($isSelf)
                                            <form
                                                method="POST"
                                                action="{{ route('owner.users.status', $u) }}"
                                                data-status-action="{{ $u->is_active ? 'deactivate' : 'activate' }}">
                                                @csrf
                                                @method('PATCH')
                                                <button
                                                    class="dash-btn {{ $u->is_active ? 'is-warn' : 'is-ok' }}"
                                                    type="submit">
                                                    {{ $u->is_active ? 'Deactivate' : 'Activate' }}
                                                </button>
                                            </form>

                                            <form
                                                method="POST"
                                                action="{{ route('owner.users.destroy', $u) }}"
                                                data-delete-confirm>
                                                @csrf
                                                @method('DELETE')
                                                <button class="dash-btn is-danger" type="submit">Delete</button>
                                            </form>
                                        @else
                                            <span class="dash-self-note">This is you</span>
                                        @endunless
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="dash-pagination">
                {{ $users->links() }}
            </div>
        @endif
    </section>
@endsection
