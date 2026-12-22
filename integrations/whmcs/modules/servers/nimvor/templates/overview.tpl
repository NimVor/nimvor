{* NimVor client area (WHMCS). Everything comes from nimvor_ClientArea() in $nimvor; nothing here talks to the panel. *}
<link href="modules/servers/nimvor/css/client.css" rel="stylesheet">
{if !$nimvor.ok}
    <div class="alert alert-warning">
        <strong>Your hosting panel is not available right now.</strong>
        {if $nimvor.error}<div class="small">{$nimvor.error|escape}</div>{/if}
    </div>
{else}
<div class="row nv-row">
    <div class="col-md-5">
        <div class="panel panel-default">
            <div class="panel-heading"><h3 class="panel-title">Package / domains</h3></div>
            <div class="panel-body text-center">
                <h4 class="nv-plan">{$nimvor.plan|escape}</h4>
                {foreach $nimvor.websites as $w}
                    <div><a href="http{if $w.https}s{/if}://{$w.domain|escape}" target="_blank" rel="noopener">{$w.domain|escape}</a>
                        {if $w.https}<span class="label label-success">HTTPS</span>{/if}{if !$w.enabled} <span class="label label-default">off</span>{/if}</div>
                {/foreach}
                <p class="nv-signin">
                    <a href="clientarea.php?action=productdetails&amp;id={$serviceid}&amp;dosinglesignon=1" class="btn btn-primary btn-block" target="_blank" rel="noopener">Open the control panel</a>
                    {if $nimvor.webmail_url}<a href="{$nimvor.webmail_url|escape}" class="btn btn-default btn-block" target="_blank" rel="noopener">Webmail</a>{/if}
                </p>
                <div class="small text-muted">Username: <code>{$nimvor.username|escape}</code>{if $nimvor.last_login_at}<br>Last sign-in: {$nimvor.last_login_at|escape}{/if}</div>
            </div>
        </div>
    </div>
    <div class="col-md-7">
        <div class="panel panel-default">
            <div class="panel-heading"><h3 class="panel-title">Usage</h3></div>
            <div class="panel-body">
                {if $nimvor.suspended}<div class="alert alert-danger">This service is suspended.</div>{/if}
                {foreach $nimvor.meters as $m}
                    <div class="nv-meter">
                        <div class="nv-meter-head"><span>{$m.label|escape}</span><strong>{$m.used} / {if $m.unlimited}unlimited{else}{$m.limit}{/if}</strong></div>
                        <progress class="nv-bar{if $m.percent >= 90} nv-hot{/if}" max="100" value="{$m.percent}"></progress>
                        {if !$m.unlimited && $m.percent >= 90}<div class="small text-danger">Near the limit of your plan.</div>{/if}
                    </div>
                {/foreach}
            </div>
        </div>
    </div>
</div>

{if !$nimvor.suspended}
<div class="panel panel-default">
    <div class="panel-heading"><h3 class="panel-title">Quick actions</h3></div>
    <div class="panel-body">
        <div class="nv-result" id="nv-result" role="status" hidden></div>
        <div class="row">
            {if $nimvor.websites}
            <form class="col-md-4 nv-form" data-fn="AddSubdomain" data-service="{$serviceid}">
                <h5>New subdomain</h5>
                <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                <input name="subdomain" class="form-control input-sm" placeholder="blog" maxlength="63" required>
                <button class="btn btn-primary btn-sm">Create</button>
            </form>
            <form class="col-md-4 nv-form" data-fn="CreateDatabase" data-service="{$serviceid}">
                <h5>New database</h5>
                <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                <input name="db_name" class="form-control input-sm" placeholder="shop_db" maxlength="31" required>
                <button class="btn btn-primary btn-sm">Create</button>
            </form>
            <form class="col-md-4 nv-form" data-fn="CreateFtpAccount" data-service="{$serviceid}">
                <h5>New FTP account</h5>
                <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                <input name="ftp_name" class="form-control input-sm" placeholder="designer" maxlength="31" required>
                <button class="btn btn-primary btn-sm">Create</button>
            </form>
            <form class="col-md-4 nv-form" data-fn="IssueSsl" data-service="{$serviceid}">
                <h5>Free HTTPS certificate</h5>
                <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}{if !$w.https}<option value="{$w.id}">{$w.domain|escape}</option>{/if}{/foreach}</select>
                <button class="btn btn-primary btn-sm">Turn on HTTPS</button>
            </form>
            <form class="col-md-4 nv-form" data-fn="StartBackup" data-service="{$serviceid}">
                <h5>Back up now</h5>
                <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                <button class="btn btn-primary btn-sm">Start backup</button>
            </form>
            {/if}
            {if $nimvor.mail_domains}
            <form class="col-md-4 nv-form" data-fn="CreateEmailAccount" data-service="{$serviceid}">
                <h5>New email account</h5>
                <select name="mail_domain_id" class="form-control input-sm">{foreach $nimvor.mail_domains as $m}<option value="{$m.id}">@{$m.domain|escape}</option>{/foreach}</select>
                <input name="email_prefix" class="form-control input-sm" placeholder="info" maxlength="64" required>
                <input name="email_pw" type="password" class="form-control input-sm" placeholder="Password (empty: make one)" autocomplete="new-password">
                <button class="btn btn-primary btn-sm">Create</button>
            </form>
            {/if}
        </div>
    </div>
</div>
{/if}

{if $nimvor.databases || $nimvor.backups}
<div class="row nv-row">
    {if $nimvor.databases}<div class="col-md-6"><div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">Databases</h3></div>
        <div class="panel-body"><ul class="nv-list">{foreach $nimvor.databases as $d}<li><code>{$d.name|escape}</code></li>{/foreach}</ul></div></div></div>{/if}
    {if $nimvor.backups}<div class="col-md-6"><div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">Latest backups</h3></div>
        <div class="panel-body"><ul class="nv-list">{foreach $nimvor.backups as $b}<li>{$b.domain|escape} · {$b.created_at|escape} · {$b.status|escape}</li>{/foreach}</ul></div></div></div>{/if}
</div>
{/if}
<input type="hidden" id="nv-token" value="{$token}">
<script src="modules/servers/nimvor/js/client.js"></script>
{/if}
