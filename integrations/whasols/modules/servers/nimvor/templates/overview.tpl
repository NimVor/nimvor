{* NimVor client area. Everything comes from nimvor_ClientArea() in $nimvor; nothing here talks to the panel. *}
<link rel="stylesheet" href="/modules/servers/nimvor/css/client.css">
{if !$nimvor.ok}
    <div class="alert alert-warning">
        <strong>{"Your hosting panel is not available right now."|Lang}</strong>
        {if $nimvor.error}<div class="small">{$nimvor.error|escape}</div>{/if}
    </div>
{else}
<div class="row nv-row">
    <div class="col-md-4">
        <div class="card p-0">
            <div class="card-header p-2"><h5 class="card-title">{"Package/Domain"|Lang}</h5></div>
            <div class="card-body text-center">
                <em>{$myservice|iset:'type_name'}</em>
                <h4 class="nv-plan">{$nimvor.plan|escape}</h4>
                {foreach $nimvor.websites as $w}
                    <div><a href="http{if $w.https}s{/if}://{$w.domain|escape}" target="_blank" rel="noopener">{$w.domain|escape}</a>
                        {if !$w.enabled}<span class="label label-default">off</span>{/if}
                        {if $w.https}<span class="label label-success">HTTPS</span>{/if}</div>
                {/foreach}
                <p class="nv-signin">
                    <a href="/client/my-service/{$myservice.id}/sso" class="btn btn-primary btn-sm col-md-12" target="_blank" rel="noopener">{"Open the control panel"|Lang}</a>
                    {if $nimvor.webmail_url}<a href="{$nimvor.webmail_url|escape}" class="btn btn-default btn-sm col-md-12" target="_blank" rel="noopener">{"Webmail"|Lang}</a>{/if}
                </p>
                <div class="small text-muted">{"Username"|Lang}: <code>{$nimvor.username|escape}</code>{if $nimvor.last_login_at}<br>{"Last sign-in"|Lang}: {$nimvor.last_login_at|escape}{/if}</div>
            </div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="card p-0">
            <div class="card-header p-2"><h5 class="card-title">{"Usage Statistics"|Lang}</h5></div>
            <div class="card-body">
                {if $nimvor.suspended}
                    <div class="alert alert-danger">{"This service is suspended."|Lang}{if $nimvor.suspend_reason} {$nimvor.suspend_reason|escape}{/if}</div>
                {/if}
                {foreach $nimvor.meters as $m}
                    <div class="nv-meter">
                        <div class="nv-meter-head"><span>{$m.label|escape}</span><strong>{$m.used} / {if $m.unlimited}{"unlimited"|Lang}{else}{$m.limit}{/if}</strong></div>
                        <progress class="nv-bar{if $m.percent >= 90} nv-hot{/if}" max="100" value="{$m.percent}"></progress>
                        {if !$m.unlimited && $m.percent >= 90}<div class="small text-danger">{"Near the limit of your plan."|Lang}</div>{/if}
                    </div>
                {/foreach}
                <div class="small text-muted">{"Last Updated"|Lang} {GetTimeAgo($myservice.last_update)}</div>
            </div>
        </div>
    </div>
</div>

{if $myservice.status == 'Active' && !$nimvor.suspended}
<div class="row nv-row">
    <div class="col-md-12">
        <div class="card p-0">
            <div class="card-header p-2"><h5 class="card-title">{"Quick actions"|Lang}</h5></div>
            <div class="card-body">
                <div class="nv-result" id="nv-result" role="status" hidden></div>
                <div class="row">
                    {if $nimvor.websites}
                    <form class="col-md-4 nv-form" data-fn="addSubdomain">
                        <h6>{"New subdomain"|Lang}</h6>
                        <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                        <input name="subdomain" class="form-control input-sm" placeholder="blog" maxlength="63" required>
                        <button class="btn btn-primary btn-sm">{"Create"|Lang}</button>
                    </form>
                    <form class="col-md-4 nv-form" data-fn="createDatabase">
                        <h6>{"New database"|Lang}</h6>
                        <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                        <input name="db_name" class="form-control input-sm" placeholder="shop_db" maxlength="31" required>
                        <button class="btn btn-primary btn-sm">{"Create"|Lang}</button>
                    </form>
                    <form class="col-md-4 nv-form" data-fn="createFtp">
                        <h6>{"New FTP account"|Lang}</h6>
                        <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                        <input name="ftp_name" class="form-control input-sm" placeholder="designer" maxlength="31" required>
                        <button class="btn btn-primary btn-sm">{"Create"|Lang}</button>
                    </form>
                    <form class="col-md-4 nv-form" data-fn="issueSsl">
                        <h6>{"Free HTTPS certificate"|Lang}</h6>
                        <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}{if !$w.https}<option value="{$w.id}">{$w.domain|escape}</option>{/if}{/foreach}</select>
                        <button class="btn btn-primary btn-sm">{"Turn on HTTPS"|Lang}</button>
                    </form>
                    <form class="col-md-4 nv-form" data-fn="startBackup">
                        <h6>{"Back up now"|Lang}</h6>
                        <select name="website_id" class="form-control input-sm">{foreach $nimvor.websites as $w}<option value="{$w.id}">{$w.domain|escape}</option>{/foreach}</select>
                        <button class="btn btn-primary btn-sm">{"Start backup"|Lang}</button>
                    </form>
                    {/if}
                    {if $nimvor.mail_domains}
                    <form class="col-md-4 nv-form" data-fn="createEmailAcct">
                        <h6>{"New email account"|Lang}</h6>
                        <select name="mail_domain_id" class="form-control input-sm">{foreach $nimvor.mail_domains as $m}<option value="{$m.id}">@{$m.domain|escape}</option>{/foreach}</select>
                        <input name="email_prefix" class="form-control input-sm" placeholder="info" maxlength="64" required>
                        <input name="email_pw" type="password" class="form-control input-sm" placeholder="{"Password (empty: make one)"|Lang}" autocomplete="new-password">
                        <button class="btn btn-primary btn-sm">{"Create"|Lang}</button>
                    </form>
                    {/if}
                </div>
            </div>
        </div>
    </div>
</div>
{/if}

{if $nimvor.databases || $nimvor.backups}
<div class="row nv-row">
    {if $nimvor.databases}
    <div class="col-md-6"><div class="card p-0"><div class="card-header p-2"><h5 class="card-title">{"Databases"|Lang}</h5></div>
        <div class="card-body"><ul class="nv-list">{foreach $nimvor.databases as $d}<li><code>{$d.name|escape}</code></li>{/foreach}</ul></div></div></div>
    {/if}
    {if $nimvor.backups}
    <div class="col-md-6"><div class="card p-0"><div class="card-header p-2"><h5 class="card-title">{"Latest backups"|Lang}</h5></div>
        <div class="card-body"><ul class="nv-list">{foreach $nimvor.backups as $b}<li>{$b.domain|escape} · {$b.created_at|escape} · {$b.status|escape}</li>{/foreach}</ul></div></div></div>
    {/if}
</div>
{/if}

<script src="/modules/servers/nimvor/js/client.js"></script>
{/if}

{if $configurableoptions}
<div class="row nv-row"><div class="col-md-12"><div class="card p-0">
    <div class="card-header p-2"><h5 class="card-title">{"Configurable options"|Lang}</h5></div>
    <div class="card-body">
        {foreach from=$configurableoptions item=configoption}
            <div class="row"><div class="col-md-4"><strong>{$configoption.optionname|escape}</strong></div>
            <div class="col-md-8">{if $configoption.optiontype eq 3}{if $configoption.selectedqty}{"yes"|Lang}{else}{"no"|Lang}{/if}{elseif $configoption.optiontype eq 4}{$configoption.selectedqty} x {$configoption.selectedoption|escape}{else}{$configoption.selectedoption|escape}{/if}</div></div>
        {/foreach}
    </div>
</div></div></div>
{/if}
