<div class="card" style="text-align:center">
  <h1>Check your phone</h1>
  <p>Enter your M-Pesa PIN to pay for <strong><?= e($purchase['package_name']) ?></strong>.</p>
  <div class="spinner" id="spin"></div>
  <p class="muted" id="msg">Waiting for M-Pesa confirmation…</p>
  <p id="retry" style="display:none"><a class="btn" href="/hotspot/<?= e(rawurlencode($tenant['slug'])) ?>/<?= (int) $router['id'] ?>">Try again</a></p>
</div>
<script>
(function () {
  var url = <?= json_encode($statusUrl) ?>, tries = 0;
  function poll() {
    tries++;
    fetch(url, {headers: {Accept: 'application/json'}, cache: 'no-store'}).then(function (r) { return r.json(); }).then(function (d) {
      if (d.status === 'paid') { location.reload(); return; }
      if (d.status === 'failed') {
        document.getElementById('spin').style.display = 'none';
        document.getElementById('msg').textContent = 'Payment not completed' + (d.reason ? ': ' + d.reason : '.');
        document.getElementById('retry').style.display = 'block';
        return;
      }
      if (tries < 100) setTimeout(poll, 3000);
    }).catch(function () { setTimeout(poll, 4000); });
  }
  setTimeout(poll, 3000);
})();
</script>
