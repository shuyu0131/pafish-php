<div class="admin-dashboard-stats">
  <?php foreach ($stats as $stat): ?>
    <?php
      $href = $stat['url'];
      if ($href && empty($statsUrlsResolved)) {
          [$path, $query] = array_pad(explode('?', $href, 2), 2, '');
          $href = url_to($path);
          if ($query !== '') $href .= (str_contains($href, '?') ? '&' : '?') . $query;
      }
      $tag = $href ? 'a' : 'div';
    ?>
    <<?= $tag ?> class="card admin-overview-card"<?php if ($href): ?> href="<?= e($href) ?>"<?php endif; ?>>
      <div class="admin-overview-label"><span class="admin-overview-icon"><?= admin_icon($stat['icon'], 18) ?></span><span><?= e($stat['label']) ?></span></div>
      <p class="admin-overview-value"><?= number_format((int) $stat['value']) ?></p>
    </<?= $tag ?>>
  <?php endforeach; ?>
</div>
