@extends('layouts.app')
@section('title', 'Administration')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">{{ $role }}</div>
    <h2>Good day, {{ Str::before(auth()->user()->name, ' ') }}</h2>
    @if($role === 'District Administrator')
      <p>Accounts and roles for {{ auth()->user()->district?->name }}, and the state of the
         platform. This role manages access within its own district and never records
         inspections or signs documents.</p>
    @else
      <p>Accounts, roles and the state of the platform. This role manages access and never
         records inspections or signs documents.</p>
    @endif
  </div>
  <div class="head-actions">
    <a href="{{ route('users.create') }}" class="btn btn-success">New Account</a>
    <a href="{{ route('users.index') }}" class="btn btn-ghost">All Accounts</a>
    <a href="{{ route('showcase') }}" class="btn btn-ghost">Access Control</a>
  </div>
</div>

{{-- ══════════ Jump links ══════════ --}}
<nav class="jump">
  <a href="#overview">Overview</a>
  <a href="#breakdown">Who holds what</a>
  @if($stale->count())<a href="#attention">Needing attention</a>@endif
  <a href="#activity">Recent activity</a>
  <a href="#platform">Platform</a>
</nav>

<h2 class="sec-head" id="overview"><span class="sec-no">1</span>Overview</h2>

<div class="stats">
  <a href="{{ $links['all'] }}" class="stat"><b>{{ $summary['total'] }}</b><span>Accounts</span></a>
  <a href="{{ $links['active'] }}" class="stat g"><b>{{ $summary['active'] }}</b><span>Active</span></a>
  <a href="{{ $links['inactive'] }}" class="stat r"><b>{{ $summary['inactive'] }}</b><span>Disabled</span></a>
  <a href="{{ $links['unset'] }}" class="stat y"><b>{{ $summary['unset'] }}</b><span>Password not set</span></a>
  <div class="stat y"><b>{{ $summary['nosig'] }}</b><span>No signature</span></div>
  <div class="stat t"><b>{{ $summary['never'] }}</b><span>Never signed in</span></div>
</div>

<h2 class="sec-head" id="breakdown"><span class="sec-no">2</span>Who holds what</h2>

<div class="grid2">
  <section>
    <h3>Accounts by role</h3>
    <div class="desc">Click a role to open its own accounts</div>
    @foreach($byRole as $role => $r)
      @if($r['url'])
        <a href="{{ $r['url'] }}" class="rowlink row">
      @else
        <div class="row">
      @endif
        <div class="nm">{{ $role }}</div>
        <div class="track"><div class="fill {{ $role === 'Administrator' ? 'weak' : 'good' }}"
             style="width:{{ round(100 * $r['count'] / max($byRole->max(fn ($x) => $x['count']), 1)) }}%"></div></div>
        <div class="v">{{ $r['count'] }}</div>
      @if($r['url'])
        </a>
      @else
        </div>
      @endif
    @endforeach
  </section>

  <section>
    <h3>Accounts by district</h3>
    <div class="desc">Click a district to open its own accounts</div>
    @foreach($byDistrict as $name => $r)
      <a href="{{ $r['url'] }}" class="rowlink row">
        <div class="nm">{{ $name }}</div>
        <div class="track"><div class="fill good"
             style="width:{{ round(100 * $r['count'] / max($byDistrict->max(fn ($x) => $x['count']), 1)) }}%"></div></div>
        <div class="v">{{ $r['count'] }}</div>
      </a>
    @endforeach
  </section>
</div>

@if($stale->count())
<section class="urgent" id="attention">
  <h3>Needing attention</h3>
  <div class="desc">Active accounts that have never been used, or whose password is still the one issued</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Issue</th><th></th></tr></thead>
      <tbody>
        @foreach($stale as $u)
          <tr>
            <td><strong>{{ $u->name }}</strong></td>
            <td style="font-size:12.5px">{{ $u->email }}</td>
            <td style="font-size:12.5px">{{ $u->roles->pluck('name')->first() }}</td>
            <td>
              @if(! $u->last_login_at)<span class="pill weak">Never signed in</span>
              @elseif($u->must_change_password)<span class="pill weak">Password not set</span>@endif
            </td>
            <td class="num"><a href="{{ route('users.index') }}" class="btn btn-ghost btn-sm">Accounts</a></td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

<section id="activity">
  <h3>Recent activity</h3>
  <div class="desc">Most recently signed in</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Name</th><th>Role</th><th>District</th><th>Signature</th><th>Last signed in</th></tr></thead>
      <tbody>
        @foreach($recent as $u)
          <tr>
            <td><strong>{{ $u->name }}</strong><br><span class="mini">{{ $u->email }}</span></td>
            <td style="font-size:12.5px">{{ $u->roles->pluck('name')->first() }}</td>
            <td style="font-size:12.5px">{{ $u->district?->name ?? 'All' }}</td>
            <td>@if($u->signature_path)<span class="pill good">Registered</span>
                @else<span class="pill weak">Not set</span>@endif</td>
            <td style="font-size:12.5px">{{ $u->last_login_at?->diffForHumans() ?? 'Never' }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>

<section id="platform">
  <h3>Platform</h3>
  <div class="desc">What the database holds</div>
  <div class="counts">
    <div><span>Premises</span><strong>{{ number_format($counts['entities']) }}</strong></div>
    <div><span>Inspections</span><strong>{{ number_format($counts['inspections']) }}</strong></div>
    <div><span>Documents</span><strong>{{ number_format($counts['documents']) }}</strong></div>
    <div><span>Fines</span><strong>{{ number_format($counts['fines']) }}</strong></div>
  </div>
  <div class="note" style="margin:20px 0 0">
    <strong>A reminder about backups</strong>
    Thirteen inspections were lost on 5 August when a database was imported over the live one.
    Confirm the nightly backup is running with <code>crontab -l</code>.
  </div>
</section>



@endsection

@push('styles')
<style>
  /* ═══════ Jump links and section dividers — not part of the global
     layout styles, so a page that uses them must carry its own copy
     (see the executive dashboard, where this pattern started). ═══════ */
  .jump{display:flex;gap:2px;flex-wrap:wrap;margin-bottom:24px;background:var(--white);
        box-shadow:var(--shadow-sm);padding:4px}
  .jump a{flex:1;text-align:center;padding:11px 14px;text-decoration:none;color:var(--body-text);
          font-family:var(--f-head);font-size:11.5px;font-weight:600;letter-spacing:.8px;
          text-transform:uppercase;transition:all .15s}
  .jump a:hover{background:var(--primary);color:#fff}

  .sec-head{display:flex;align-items:center;gap:11px;font-family:var(--f-head);font-size:13px;
            font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:var(--tertiary);
            margin:30px 0 14px;padding-bottom:9px;border-bottom:2px solid var(--border);
            scroll-margin-top:18px}
  .sec-head:first-of-type{margin-top:0}
  .sec-no{display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;
          flex-shrink:0;background:var(--primary);color:#fff;border-radius:50%;
          font-size:12px;font-weight:700;letter-spacing:0}

  .rowlink{text-decoration:none;color:inherit;transition:background .15s;display:flex}
  .rowlink:hover{background:var(--canvas)}

  section.urgent{border-left:4px solid var(--warning)}
  .counts{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:1px;background:var(--border)}
  .counts > div{background:var(--white);padding:18px 20px}
  .counts span{display:block;font-family:var(--f-head);font-size:10.5px;letter-spacing:.8px;
               text-transform:uppercase;color:var(--tertiary);font-weight:600}
  .counts strong{display:block;font-family:var(--f-head);font-size:24px;color:var(--primary);margin-top:4px}
  .mini{font-size:11.5px;color:var(--tertiary)}
  code{background:var(--canvas);padding:1px 6px;font-size:12.5px}
</style>
@endpush
