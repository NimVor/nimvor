<?php
/**
 * @var \NimVorSite\Core\View $v
 * @var list<array{question: string, yes: int, no: int}> $votes
 * @var array<string, array{0: string, 1: string}> $titles question id => [question, category]
 */
$v->layout('layouts/app');
$v->share('area', 'admin');
$v->set('title', 'Q&A votes');
$yes = array_sum(array_column($votes, 'yes'));
$no = array_sum(array_column($votes, 'no'));
?>
<div class="app-top"><div><h1>Q&amp;A votes</h1><p class="muted mb-0">The &ldquo;Was this helpful?&rdquo; answers from <a href="/resources/community">Questions and answers</a>, the least helpful first. Only the question, yes or no and the time are kept.</p></div></div>
<?php if ($votes === []): ?><div class="panel empty">No votes yet.</div><?php else: ?>
<p><strong><?= (int) $yes ?></strong> helpful, <strong><?= (int) $no ?></strong> not helpful.</p>
<div class="table-wrap"><table class="data"><thead><tr><th>Question</th><th>Category</th><th>Helpful</th><th>Not helpful</th></tr></thead><tbody>
    <?php foreach ($votes as $r): $t = $titles[$r['question']] ?? null; ?>
        <tr>
            <td><?= $t !== null ? '<a href="/resources/community#' . e($r['question']) . '">' . e($t[0]) . '</a>' : '<span class="muted">' . e($r['question']) . ' (no longer on the page)</span>' ?></td>
            <td><?= e($t[1] ?? '') ?></td>
            <td><?= (int) $r['yes'] ?></td>
            <td><?= (int) $r['no'] ?></td>
        </tr>
    <?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
