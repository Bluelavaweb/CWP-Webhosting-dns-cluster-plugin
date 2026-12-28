<?php
if(!isset($include_path)){echo "invalid access";exit();}
require_once __DIR__ . '/cwp_dnscluster/lib.php';
?>
<div id="cwp_dnscluster">
<style>
#cwp_dnscluster .d-wrap{overflow-x:auto}
#cwp_dnscluster .d-err{color:#a94442;max-width:520px;word-break:break-word}
#cwp_dnscluster .panel-heading .btn{margin-top:-3px}
</style>
<h4>DNS Cluster Connector</h4>
<p>Copies the DNS zones on this server to your WebHosting DNS Cluster. Changes are picked up within about a minute.</p>
<div id="d-alert" aria-live="polite"></div>
<div id="d-removed"></div>

<ul class="nav nav-tabs" id="d-tabs" style="margin-bottom:15px">
  <li class="active"><a href="#d-main">Zones and settings</a></li>
  <li><a href="#d-hooks">Instant updates</a></li>
</ul>

<div id="d-hooks" class="d-tab" style="display:none">
<div class="panel panel-default">
  <div class="panel-heading"><strong>CWP hooks</strong> <span id="d-hsum"></span></div>
  <div class="panel-body">
    <p>Optional. Hooks start a sync a few seconds after a change in CWP. The check every minute stays on and catches anything a hook misses, such as files edited by hand.</p>
    <div id="d-hnote"></div>
    <button type="button" class="btn btn-primary" id="d-hin">Install hooks</button>
    <button type="button" class="btn btn-default" id="d-hrm">Remove hooks</button>
  </div>
  <div class="d-wrap"><table class="table table-striped">
    <thead><tr><th>Event</th><th>Hook</th><th>Status</th><th>Last triggered</th></tr></thead>
    <tbody id="d-hrows"></tbody>
  </table></div>
</div>
</div>

<div id="d-main" class="d-tab">
<div class="panel panel-default">
  <div class="panel-heading"><strong>Connection</strong></div>
  <div class="panel-body">
    <form id="d-form" autocomplete="off">
      <div class="row">
        <div class="form-group col-md-6"><label for="d-url">Cluster URL</label>
          <input id="d-url" name="url" class="form-control" placeholder="https://dns.example.com:8899" required></div>
        <div class="form-group col-md-6"><label for="d-token">Ingress token</label>
          <input id="d-token" name="token" type="password" class="form-control" autocomplete="new-password">
          <span class="help-block">On the cluster: Admin, Ingress Sources, New Source, type CWP.</span></div>
      </div>
      <div class="row">
        <div class="form-group col-md-6"><label for="d-ns">Cluster name servers (optional)</label>
          <input id="d-ns" name="nameservers" class="form-control" placeholder="ns1.example.com, ns2.example.com">
          <span class="help-block">Replaces the NS records in the copy sent to the cluster. Zones on this server are not changed.</span></div>
        <div class="form-group col-md-6"><label for="d-ex">Zones to skip (optional)</label>
          <input id="d-ex" name="exclude" class="form-control" placeholder="internal.example.com"></div>
      </div>
      <div class="row">
        <div class="form-group col-md-6"><label for="d-ca">CA certificate file (self-signed clusters only)</label>
          <input id="d-ca" name="ca_file" class="form-control" placeholder="/etc/cwp_dnscluster/ca.pem"></div>
        <div class="form-group col-md-6"><label for="d-fmt">API format</label>
          <select id="d-fmt" name="format" class="form-control">
            <option value="auto">Detect automatically</option>
            <option value="zonefile">Zone file (/api/ingress/zones)</option>
            <option value="records">Record list (/ingress/zone)</option>
          </select></div>
      </div>
      <div class="checkbox"><label><input type="checkbox" id="d-on" name="enabled" value="1"> Sync all zones automatically</label></div>
      <button type="submit" class="btn btn-primary">Save</button>
      <button type="button" class="btn btn-default" id="d-check">Check connection</button>
    </form>
  </div>
</div>

<div class="panel panel-default">
  <div class="panel-heading"><strong>Zones</strong> <span id="d-sum"></span>
    <button type="button" class="btn btn-default btn-xs pull-right" id="d-all">Push all again</button></div>
  <div class="d-wrap"><table class="table table-striped table-hover">
    <thead><tr><th>Zone</th><th>Status</th><th>Last pushed</th><th></th></tr></thead>
    <tbody id="d-rows"><tr><td colspan="4">Loading...</td></tr></tbody>
  </table></div>
</div>
</div>

<script>
(function ($) {
  var URL_ = 'loader_ajax.php?ajax=cwp_dnscluster&acc=', CSRF = <?= cwp_dnscluster_json(cwp_dnscluster_csrf()) ?>;
  var LABEL = {ok: ['success', 'Synced'], pending: ['info', 'Waiting'], error: ['danger', 'Failed'], excluded: ['default', 'Skipped']};
  var HOOK = {ok: ['success', 'Installed'], missing: ['default', 'Not installed'], outdated: ['warning', 'Needs repair'], other: ['info', 'Used by another script']};
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
  function when(t) { return t ? new Date(t * 1000).toLocaleString() : 'Never'; }
  function say(type, msg) { $('#d-alert').html('<div class="alert alert-' + type + '" role="alert">' + esc(msg) + '</div>'); }
  function api(acc, data) {
    var d = $.Deferred();
    $.ajax({url: URL_ + acc, dataType: 'json', type: data ? 'POST' : 'GET', data: data ? $.extend({csrf: CSRF}, data) : {}})
      .done(function (r) { if (r && r.ok) { d.resolve(r.data); } else { d.reject((r && r.error) || 'Request failed'); } })
      .fail(function (x) { d.reject((x.responseJSON && x.responseJSON.error) || 'Request failed. Reload the page and log in again.'); });
    return d.promise();
  }
  function act(btn, acc, data, done) {
    $(btn).prop('disabled', true);
    api(acc, data).done(done).fail(function (e) { say('danger', e); })
      .always(function () { $(btn).prop('disabled', false); load(false); });
  }
  function load(form) {
    api('status').done(function (s) {
      var h = '', n = {ok: 0, pending: 0, error: 0, excluded: 0}, c = s.config;
      $.each(s.zones, function (i, z) {
        var l = LABEL[z.status]; n[z.status]++;
        h += '<tr><td>' + esc(z.zone) + '</td><td><span class="label label-' + l[0] + '">' + l[1] + '</span>' +
          (z.status === 'error' ? '<div class="d-err">' + esc(z.error) + '</div>' : '') + '</td><td>' + esc(when(z.synced)) +
          '</td><td><button type="button" class="btn btn-default btn-xs d-push" data-z="' + esc(z.zone) + '">Push now</button></td></tr>';
      });
      $('#d-rows').html(h || '<tr><td colspan="4">No master zones found in named.conf.</td></tr>');
      $('#d-sum').text(n.ok + ' synced, ' + n.pending + ' waiting, ' + n.error + ' failed. Last run: ' + when(s.last_run));
      h = '';
      $.each(s.removed, function (i, r) { h += '<li>' + esc(r.zone) + ' <button type="button" class="btn btn-default btn-xs d-dis" data-z="' + esc(r.zone) + '">Done</button></li>'; });
      $('#d-removed').html(h ? '<div class="alert alert-warning"><strong>Delete these zones on the cluster</strong><p>They were removed from this server. The cluster has no documented delete call, so it still answers for them.</p><ul>' + h + '</ul></div>' : '');
      var hn = {ok: 0, missing: 0, outdated: 0, other: 0}; h = '';
      $.each(s.hooks, function (i, k) {
        var l = HOOK[k.state]; hn[k.state]++;
        h += '<tr><td>' + esc(k.label) + '</td><td><code>' + esc(k.event) + '</code></td><td><span class="label label-' + l[0] + '">' + l[1] + '</span></td><td>' + esc(when(k.last)) + '</td></tr>';
      });
      $('#d-hrows').html(h);
      $('#d-hsum').text(hn.ok + ' of ' + s.hooks.length + ' installed');
      $('#d-hin').text(hn.ok + hn.outdated ? 'Repair hooks' : 'Install hooks').toggle(hn.missing + hn.outdated > 0);
      $('#d-hrm').toggle(hn.ok + hn.outdated > 0);
      h = '';
      if (hn.other) { h += '<div class="alert alert-info">Hooks marked "Used by another script" already have a file from something else. It is left alone, and the check every minute covers those events.</div>'; }
      if (!c.enabled) { h += '<div class="alert alert-warning">Automatic sync is off, so hooks do nothing yet. Turn it on under Zones and settings.</div>'; }
      $('#d-hnote').html(h);
      if (form) {
        $('#d-url').val(c.url); $('#d-ns').val(c.nameservers.join(', ')); $('#d-ex').val(c.exclude.join(', '));
        $('#d-ca').val(c.ca_file); $('#d-fmt').val(c.format); $('#d-on').prop('checked', !!c.enabled);
        if (s.last_error) { say('danger', s.last_error); }
      }
      $('#d-token').attr('placeholder', c.has_token ? 'Saved. Leave empty to keep it.' : '');
    }).fail(function (e) { say('danger', e); });
  }
  $('#d-form').on('submit', function (e) {
    e.preventDefault();
    var d = {enabled: $('#d-on').prop('checked') ? '1' : '0'};
    $.each(['url', 'token', 'nameservers', 'exclude', 'ca_file', 'format'], function (i, k) { d[k] = $('#d-form [name=' + k + ']').val(); });
    act($(this).find('[type=submit]'), 'save', d, function () { $('#d-token').val(''); say('success', 'Settings saved.'); });
  });
  $('#d-tabs a').on('click', function (e) {
    e.preventDefault();
    $(this).parent().addClass('active').siblings().removeClass('active');
    $('#cwp_dnscluster .d-tab').hide();
    $($(this).attr('href')).show();
  });
  $('#d-hin').on('click', function () { act(this, 'hooksinstall', {x: 1}, function () { say('success', 'Hooks installed.'); }); });
  $('#d-hrm').on('click', function () { act(this, 'hooksremove', {x: 1}, function () { say('success', 'Hooks removed. The check every minute still runs.'); }); });
  $('#d-check').on('click', function () {
    act(this, 'check', {x: 1}, function () { say('success', 'The cluster answers and its certificate is valid. Push one zone to test the token.'); });
  });
  $('#d-all').on('click', function () { act(this, 'pushall', {x: 1}, function () { say('info', 'Push started. The list updates as zones finish.'); }); });
  $('#d-rows').on('click', '.d-push', function () { var z = $(this).attr('data-z'); act(this, 'push', {zone: z}, function () { say('success', z + ' was accepted by the cluster.'); }); });
  $('#d-removed').on('click', '.d-dis', function () { act(this, 'dismiss', {zone: $(this).attr('data-z')}, function () {}); });
  load(true);
  setInterval(function () { if (!document.hidden) { load(false); } }, 20000);
})(jQuery);
</script>
</div>
