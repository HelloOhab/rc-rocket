/**
 * Rhythm Speed Optimizer admin: the Preload and Housekeeping tabs.
 *
 * Plain JavaScript over WordPress's own React and components, like app.js,
 * so there is no build step. app.js renders these through
 * window.RhythmSpeedPanels; this file must load first.
 */
(function () {
  var el = wp.element.createElement;
  var Fragment = wp.element.Fragment;
  var useState = wp.element.useState;
  var useEffect = wp.element.useEffect;
  var c = wp.components;

  var lines = function (value) {
    return Array.isArray(value) ? value.join('\n') : '';
  };
  var list = function (text) {
    return text.split('\n').map(function (line) { return line.trim(); }).filter(Boolean);
  };

  // ------------------------------------------------------------- Preload

  function Preload(props) {
    var p = props.settings.preload || {};
    var set = function (key) {
      return function (value) { props.update('preload', key, value); };
    };

    return el(
      Fragment,
      null,
      el(
        c.PanelBody,
        { title: 'Link preloading', initialOpen: true },
        el(c.ToggleControl, {
          label: 'Preload pages before the click',
          help: 'When a visitor hovers or presses on a link, the browser starts fetching that page, so it opens almost instantly. Logged-in users, the cart, checkout, the Divi builder and action links are never preloaded.',
          checked: !!p.links,
          onChange: set('links'),
        }),
        p.links && el(c.SelectControl, {
          label: 'How',
          value: p.links_mode || 'prefetch',
          options: [
            { label: 'Prefetch: download the HTML (recommended)', value: 'prefetch' },
            { label: 'Prerender: download and render the whole page', value: 'prerender' },
          ],
          help: 'Prerender is faster still, but runs the next page\'s scripts in the background. Analytics and chat widgets usually cope; test before using it on a site with a booking or payment flow.',
          onChange: set('links_mode'),
        }),
        p.links && el(c.SelectControl, {
          label: 'When',
          value: p.links_eagerness || 'moderate',
          options: [
            { label: 'On hover (recommended)', value: 'moderate' },
            { label: 'Only on press', value: 'conservative' },
            { label: 'As soon as a link is visible', value: 'eager' },
          ],
          onChange: set('links_eagerness'),
        }),
        p.links && el(c.TextareaControl, {
          label: 'Never preload these',
          help: 'One path per line, * as a wildcard, for example /book-now/* or /go/*.',
          value: lines(p.links_exclusions),
          onChange: function (value) { set('links_exclusions')(list(value)); },
        }),
        el('p', { className: 'rso-note' },
          'On Kinsta a preloaded page is answered from the edge cache, so preloading costs your server nothing.'
        )
      ),
      el(
        c.PanelBody,
        { title: 'Fonts', initialOpen: true },
        el(c.TextareaControl, {
          label: 'Preload these font files',
          help: 'One URL per line, at most six: the fonts your header and hero headline use. Find them in the browser\'s Network tab, filtered to Font. Preloading fonts the page does not use slows it down.',
          value: lines(p.fonts),
          onChange: function (value) { set('fonts')(list(value)); },
        })
      ),
      el(
        c.PanelBody,
        { title: 'DNS prefetch', initialOpen: false },
        el(c.TextareaControl, {
          label: 'Look these domains up early',
          help: 'One per line. Third parties the page reaches later: analytics, chat, maps, booking widgets. For origins needed during the first paint, use Preconnect on the JavaScript tab instead.',
          value: lines(p.dns_prefetch),
          onChange: function (value) { set('dns_prefetch')(list(value)); },
        })
      )
    );
  }

  // -------------------------------------------------------- Housekeeping

  var ITEMS = [
    { key: 'revisions', label: 'Old revisions', help: 'Divi saves a full copy of the layout on every builder save.' },
    { key: 'auto_drafts', label: 'Auto-drafts older than a week' },
    { key: 'trashed_posts', label: 'Posts in the trash', help: 'Permanently deleted. Off by default: the trash is someone\'s undo button.' },
    { key: 'spam_comments', label: 'Spam comments' },
    { key: 'trashed_comments', label: 'Comments in the trash' },
    { key: 'expired_transients', label: 'Expired transients' },
    { key: 'optimize_tables', label: 'Optimize fragmented tables', help: 'Rebuilds tables with more than 1 MB of reclaimable space. Briefly locks each table; run it overnight on a busy site.' },
  ];

  function Housekeeping(props) {
    var d = props.settings.database || {};
    var hb = (props.settings.assets || {}).heartbeat || {};
    var setDb = function (key) {
      return function (value) { props.update('database', key, value); };
    };
    var setHb = function (key) {
      return function (value) {
        var next = Object.assign({}, hb);
        next[key] = value;
        props.update('assets', 'heartbeat', next);
      };
    };

    var state = useState(null);
    var counts = state[0], setCounts = state[1];
    var busyState = useState(false);
    var busy = busyState[0], setBusy = busyState[1];
    var noticeState = useState(null);
    var notice = noticeState[0], setNotice = noticeState[1];

    var load = function () {
      props.api('/database').then(setCounts).catch(function (e) { setNotice({ status: 'error', text: e.message }); });
    };

    useEffect(load, []);

    var clean = function (items) {
      setBusy(true);
      props.api('/database', { method: 'POST', data: { items: items } })
        .then(function (result) {
          var total = Object.keys(result.removed).reduce(function (sum, k) { return sum + result.removed[k]; }, 0);
          setNotice({ status: 'success', text: total ? 'Removed ' + total + ' rows.' : 'Nothing to remove.' });
          setCounts(Object.assign({}, counts, { counts: result.counts }));
        })
        .catch(function (e) { setNotice({ status: 'error', text: e.message }); })
        .then(function () { setBusy(false); });
    };

    var ticked = ITEMS.filter(function (item) { return !!d[item.key]; }).map(function (item) { return item.key; });

    var heartbeatOptions = [
      { label: 'Leave as is', value: 'default' },
      { label: 'Reduce', value: 'reduce' },
      { label: 'Disable', value: 'disable' },
    ];

    return el(
      Fragment,
      null,
      el(SharedLists, { settings: props.settings, update: props.update, api: props.api }),
      notice && el(c.Notice, { status: notice.status, onRemove: function () { setNotice(null); } }, notice.text),
      el(
        c.PanelBody,
        { title: 'Database cleanup', initialOpen: true },
        el('p', { className: 'rso-note' },
          'Ticked items are cleaned on the schedule below, or now with the button. Large backlogs clear 500 rows per item per run. Take a backup first if you have never run a cleanup on this site.'
        ),
        ITEMS.map(function (item) {
          var count = counts && counts.counts ? counts.counts[item.key] : null;
          return el(c.ToggleControl, {
            key: item.key,
            label: item.label + (count === null ? '' : ' (' + count + ')'),
            help: item.help,
            checked: !!d[item.key],
            onChange: setDb(item.key),
          });
        }),
        d.revisions && el(c.RangeControl, {
          label: 'Revisions to keep per post',
          value: typeof d.revisions_keep === 'number' ? d.revisions_keep : 5,
          min: 1,
          max: 50,
          onChange: setDb('revisions_keep'),
        }),
        el(c.SelectControl, {
          label: 'Clean automatically',
          value: d.schedule || 'off',
          options: [
            { label: 'Never', value: 'off' },
            { label: 'Daily', value: 'daily' },
            { label: 'Weekly', value: 'weekly' },
            { label: 'Monthly', value: 'monthly' },
          ],
          onChange: setDb('schedule'),
        }),
        el(
          'div',
          { className: 'rso-actions' },
          el(c.Button, {
            variant: 'secondary',
            isBusy: busy,
            disabled: busy || !ticked.length,
            onClick: function () { clean(ticked); },
          }, 'Clean ticked items now'),
          busy && el(c.Spinner, null)
        ),
        counts && counts.last_run && counts.last_run.time && el('p', { className: 'rso-note' },
          'Last run ' + new Date(counts.last_run.time * 1000).toLocaleString() + '.',
          counts.next_run ? ' Next run ' + new Date(counts.next_run * 1000).toLocaleString() + '.' : ''
        ),
        el('p', { className: 'rso-note' }, 'Settings changes, including the schedule, take effect when you save.')
      ),
      el(
        c.PanelBody,
        { title: 'Heartbeat', initialOpen: true },
        el('p', { className: 'rso-note' },
          'WordPress polls the server every 15 to 60 seconds from every open tab. On Kinsta each poll is an uncached PHP request that counts against your plan.'
        ),
        el(c.SelectControl, {
          label: 'On the front end',
          value: hb.frontend || 'default',
          options: heartbeatOptions,
          onChange: setHb('frontend'),
        }),
        el(c.SelectControl, {
          label: 'In the dashboard',
          value: hb.backend || 'default',
          options: heartbeatOptions,
          help: 'Disabling it here also removes the "your session expired" login prompt.',
          onChange: setHb('backend'),
        }),
        el(c.SelectControl, {
          label: 'In the post and Divi editors',
          value: hb.editor || 'default',
          options: heartbeatOptions.slice(0, 2),
          help: 'Can be slowed but not stopped: post locking and autosave recovery depend on it.',
          onChange: setHb('editor'),
        }),
        el(c.RangeControl, {
          label: 'Reduced interval (seconds)',
          value: hb.interval || 120,
          min: 15,
          max: 120,
          onChange: setHb('interval'),
        })
      )
    );
  }

  // ---------------------------------------------------------- Presets

  /**
   * One click to a known-good level, on the Overview tab. Applying is a
   * normal save: it shows up in Safety > Change history with a rollback.
   */
  function PresetBar(props) {
    var listState = useState(null);
    var catalogue = listState[0], setCatalogue = listState[1];
    var busyState = useState('');
    var busy = busyState[0], setBusy = busyState[1];
    var errorState = useState(null);
    var error = errorState[0], setError = errorState[1];

    useEffect(function () {
      props.api('/preset').then(function (r) { setCatalogue(r.presets); }).catch(function (e) { setError(e.message); });
    }, []);

    if (!catalogue) {
      return null;
    }

    var current = (props.settings.general || {}).preset || 'custom';

    var apply = function (name) {
      setBusy(name);
      setError(null);
      props.api('/preset', { method: 'POST', data: { name: name } })
        .then(function (r) { props.onApplied(r.settings); })
        .catch(function (e) { setError(e.message); })
        .then(function () { setBusy(''); });
    };

    return el(
      'section',
      { className: 'rso-presets' },
      el('h2', { className: 'rso-presets__title' }, 'Optimization level'),
      el('p', { className: 'rso-note' },
        current === 'custom'
          ? 'Custom: settings have been tuned by hand. Pick a level to reset every speed option to it; exclusions and rules you added are kept.'
          : 'Every speed option follows the level below. Change any setting and this becomes Custom.'
      ),
      error && el(c.Notice, { status: 'error', isDismissible: false }, error),
      props.dirty && el(c.Notice, { status: 'warning', isDismissible: false }, 'Save or discard your unsaved changes before switching level.'),
      el(
        'div',
        { className: 'rso-presets__grid' },
        Object.keys(catalogue).map(function (name) {
          var active = name === current;
          return el(
            'div',
            { key: name, className: 'rso-preset' + (active ? ' is-active' : '') },
            el('strong', { className: 'rso-preset__name' }, catalogue[name].label, active ? ' — active' : ''),
            el('p', { className: 'rso-preset__text' }, catalogue[name].description),
            el(c.Button, {
              variant: active ? 'secondary' : 'primary',
              isBusy: busy === name,
              disabled: !!busy || props.dirty,
              onClick: function () { apply(name); },
            }, active ? 'Re-apply' : 'Use ' + catalogue[name].label)
          );
        })
      )
    );
  }

  // ------------------------------------------------- Hero detection (Media)

  var DEVICE_TYPES = { img: 'Image', bg: 'Background image', video: 'Video poster', text: 'Text' };

  function describe(m) {
    if (!m) return '—';
    var name = DEVICE_TYPES[m.type] || m.type;
    if (!m.url) return name;
    var file = m.url.split('?')[0].split('/').pop();
    return el('span', { title: m.url }, name + ': ' + file);
  }

  function HeroDetection(props) {
    var m = props.settings.media || {};
    var set = function (key) {
      return function (value) { props.update('media', key, value); };
    };
    var divi = props.status && props.status.divi && props.status.divi.active;

    var itemsState = useState(null);
    var items = itemsState[0], setItems = itemsState[1];
    var busyState = useState(false);
    var busy = busyState[0], setBusy = busyState[1];
    var noticeState = useState(null);
    var notice = noticeState[0], setNotice = noticeState[1];

    var load = function () {
      if (!props.api) return;
      props.api('/lcp/measurements').then(function (r) { setItems(r.items || []); }).catch(function () { setItems([]); });
    };

    useEffect(load, []);

    var reset = function () {
      setBusy(true);
      props.api('/lcp/measurements', { method: 'DELETE' })
        .then(function () { setItems([]); setNotice({ status: 'success', text: 'Measurements cleared and the cache emptied. Pages are measured again as visitors arrive.' }); })
        .catch(function (e) { setNotice({ status: 'error', text: e.message }); })
        .then(function () { setBusy(false); });
    };

    return el(
      c.PanelBody,
      { title: 'Hero image and backgrounds', initialOpen: true },
      notice && el(c.Notice, { status: notice.status, onRemove: function () { setNotice(null); } }, notice.text),
      el(c.ToggleControl, {
        label: 'Detect each page\'s hero automatically',
        help: 'Visitors\' browsers report which element is the Largest Contentful Paint, separately for phones and computers. That image, or Divi section background, is then requested first on every visit. Needs "Prioritise the first images" above.',
        checked: !!m.lcp_detect,
        onChange: set('lcp_detect'),
      }),
      el(c.ToggleControl, {
        label: 'Lazy load Divi background images',
        help: 'Section, row and module backgrounds load as the visitor scrolls near them, not all at once. The first three sections always load immediately.' + (divi ? '' : ' Applies only on Divi sites.'),
        checked: !!m.lazy_backgrounds,
        onChange: set('lazy_backgrounds'),
      }),
      m.lcp_detect && items && el(
        Fragment,
        null,
        items.length
          ? el(
            'table',
            { className: 'widefat striped rso-lcp-table' },
            el('thead', null, el('tr', null, el('th', null, 'Page'), el('th', null, 'Phone'), el('th', null, 'Computer'))),
            el('tbody', null, items.slice(0, 30).map(function (row) {
              return el('tr', { key: row.key },
                el('td', null, row.url ? el('a', { href: row.url, target: '_blank', rel: 'noopener' }, row.label || row.url) : row.label),
                el('td', null, describe(row.mobile)),
                el('td', null, describe(row.desktop))
              );
            }))
          )
          : el('p', { className: 'rso-note' }, 'Nothing measured yet. Pages are measured as visitors arrive; most sites have their main pages measured within a day.'),
        el('div', { className: 'rso-actions' },
          el(c.Button, { variant: 'secondary', isBusy: busy, disabled: busy, onClick: reset }, 'Measure every page again')
        )
      )
    );
  }

  // ------------------------------------------------------------- Easy view
  //
  // One page for people who manage a site but do not build it: is the site
  // healthy, how hard should Rhythm Speed Optimizer work, clear the cache, and what to do
  // when something looks wrong. Every technical option is still one click
  // away under Advanced.

  var LEVELS = [
    { name: 'safe', title: 'Careful', text: 'Speeds up images, fonts and caching, and never changes how a page behaves. Choose this if the site uses many plugins or something stopped working on a faster level.' },
    { name: 'recommended', title: 'Recommended', text: 'The right choice for almost every Divi site. Also waits to load scripts until a visitor scrolls or taps. If visitors start seeing errors, Rhythm Speed Optimizer switches itself back automatically and emails you.' },
    { name: 'maximum', title: 'Fastest', text: 'Everything above, plus each page gets only the CSS it uses, and a few extra tricks. After switching, look through your main pages on a phone: popups, sticky headers and overlapping sections are the things to check.' }
  ];

  var STATUS_WORDS = { fail: 'Needs fixing', warn: 'Worth a look', pass: 'OK', info: 'Info' };

  // What each check means for someone who does not build websites. The
  // check's own text stays available under "Technical details".
  var PLAIN = {
    page_cache_hit: ['Pages are not being cached', 'Your host normally keeps a ready-made copy of each page so it opens instantly. Right now every visitor waits for the page to be built from scratch, which is slow.', 'Ask whoever looks after the site to check the technical details below. Often a tracking or cookie-banner plugin causes it.'],
    kinsta_purge: ['Rhythm Speed Optimizer cannot clear Kinsta\'s cache', 'After you change the design, visitors may keep seeing the old version for a while.', 'After design changes, clear the cache in MyKinsta as well, and ask Kinsta support to check their "MU plugin".'],
    divi: ['Divi was not found', 'Rhythm Speed Optimizer works best with the Divi theme. Without it, the Divi-specific speed features stay off.', 'Nothing to do if this site does not use Divi.'],
    updates: ['Plugin updates', 'A newer version of Rhythm Speed Optimizer may be available.', 'Update Rhythm Speed Optimizer from Dashboard → Updates.'],
    uploads: ['Rhythm Speed Optimizer cannot save files', 'The uploads folder cannot be written to, so fonts and some speed features cannot work.', 'Ask your host to fix the permissions of the wp-content/uploads folder.'],
    safe_mode: ['Safe mode is on', 'Rhythm Speed Optimizer is not speeding up the site for visitors right now.', 'Once the problem that led to it is sorted, turn Rhythm Speed Optimizer back on below.'],
    modules: ['All speed features are off', 'Nothing is being optimized.', 'Choose a level below, such as Recommended.'],
    fetch: ['Rhythm Speed Optimizer cannot open your home page', 'To run these checks, Rhythm Speed Optimizer visits your own home page, and that visit failed. Your site itself may be fine.', 'Ask your host whether "loopback requests" are blocked.'],
    pipeline: ['Visitors are not getting the faster version', 'The home page came back without Rhythm Speed Optimizer\'s changes.', 'Clear the whole cache below, then press "Check again".'],
    beacon: ['Error reporting is not running', 'Rhythm Speed Optimizer cannot notice if a page breaks for visitors, so the automatic safety switch cannot help.', 'Clear the whole cache below, then press "Check again".'],
    animations: ['Many animations on the home page', 'Each animated element starts hidden until it plays, which makes the page feel slower, especially on phones.', 'Consider the Fastest level, or remove animations you do not need in Divi.'],
    defer: ['Scripts are not being deferred', 'Scripts load in a way that holds up the page.', 'Choose the Recommended level below.'],
    delay: ['Scripts are not being delayed', 'Scripts such as chat widgets and trackers load before the page is shown.', 'Choose the Recommended level below.'],
    jquery: ['A common script is loading in the wrong order', 'jQuery, a script most plugins need, is not ready when the page expects it. This can break buttons, sliders or forms.', 'Pass the technical details below to whoever looks after the site.'],
    lazy: ['Images load all at once', 'Images further down the page are downloaded before anyone scrolls to them.', 'Choose the Recommended level below.'],
    lcp: ['The main image is not marked as most important', 'Browsers cannot tell which picture to load first, so the top of the page appears later.', 'Usually nothing to do on Divi: the main picture is often a section background, which Rhythm Speed Optimizer handles separately.'],
    video_poster: ['A background video has no still image', 'Until the video starts there is an empty space, and phones on slow connections may show nothing at all.', 'In Divi, give the same section a Background Image. Rhythm Speed Optimizer uses it automatically.'],
    video: ['A background video loads straight away', 'The video downloads before the rest of the page, which is heavy on phones.', 'In Divi, give the same section a Background Image. Rhythm Speed Optimizer can then show it first.'],
    video_source: ['A video is stored on another website', 'If that website changes or removes the file, the video disappears from your page.', 'Upload the video to your own Media Library and use that copy.'],
    inventory: ['Rhythm Speed Optimizer is still learning your pages', 'It records which files each page uses. This fills in by itself as people visit.', 'Nothing to do. It completes within a day of normal traffic.'],
    fonts: ['Fonts still come from Google', 'Copying them to your own site failed, so every visit asks Google first.', 'Press "Check again" tomorrow. If it persists, pass the details on.'],
    errors: ['Visitors saw errors in the last day', 'Something on the site is not working for some visitors.', 'Pass the technical details below to whoever looks after the site. The full list is under Advanced → Safety.'],
    divi_perf: ['Some of Divi\'s speed options are off', 'Divi has its own speed settings, and they work well alongside Rhythm Speed Optimizer.', 'In Divi → Theme Options → Performance, switch on the options listed below.'],
  };

  function Health(props) {
    var resultState = useState(null);
    var result = resultState[0], setResult = resultState[1];
    var errorState = useState(null);
    var error = errorState[0], setError = errorState[1];
    var busyState = useState(false);
    var busy = busyState[0], setBusy = busyState[1];

    var run = function () {
      setBusy(true);
      setError(null);
      props.api('/self-test')
        .then(function (r) { setResult(r); })
        .catch(function (e) { setError(e.message); })
        .then(function () { setBusy(false); });
    };

    useEffect(run, []);

    var open = result ? result.checks.filter(function (x) { return x.status === 'fail' || x.status === 'warn'; }) : [];
    open.sort(function (x, y) { return (x.status === 'fail' ? 0 : 1) - (y.status === 'fail' ? 0 : 1); });

    var headline = !result ? 'Checking your site…'
      : result.summary.fail ? 'Something needs fixing'
      : result.summary.warn ? 'Your site is fast, with ' + result.summary.warn + (result.summary.warn === 1 ? ' thing' : ' things') + ' worth a look'
      : 'Everything is working';

    return el('section', { className: 'rso-easy__card rso-easy__health is-' + (!result ? 'pending' : result.summary.fail ? 'fail' : result.summary.warn ? 'warn' : 'pass') },
      el('div', { className: 'rso-easy__head' },
        el('h2', null, headline),
        el(c.Button, { variant: 'secondary', isBusy: busy, disabled: busy, onClick: run }, busy ? 'Checking…' : 'Check again')
      ),
      error && el(c.Notice, { status: 'error', isDismissible: false }, 'The check could not run: ' + error),
      result && el('p', { className: 'rso-note' }, result.summary.pass + ' checks passed. ' + (open.length ? 'Here is what to look at, most important first:' : 'Nothing to do here.')),
      open.length > 0 && el('ul', { className: 'rso-easy__issues' },
        open.slice(0, 6).map(function (x) {
          var plain = PLAIN[x.id];

          return el('li', { key: x.id + x.label, className: 'is-' + x.status },
            el('span', { className: 'rso-easy__tag' }, STATUS_WORDS[x.status]),
            el('strong', null, plain ? plain[0] : x.label),
            el('p', null, plain ? plain[1] : x.detail),
            (plain ? plain[2] : x.fix) && el('p', { className: 'rso-easy__fix' }, el('b', null, 'What to do: '), plain ? plain[2] : x.fix),
            plain && el('details', { className: 'rso-easy__details' },
              el('summary', null, 'Technical details'),
              el('p', null, x.label + ': ' + x.detail),
              x.fix && el('p', null, x.fix)
            )
          );
        })
      ),
      open.length > 6 && el('p', { className: 'rso-note' }, (open.length - 6) + ' more under System check.')
    );
  }

  function EasyHome(props) {
    var current = (props.settings.general || {}).preset || 'custom';
    var safeMode = !!(props.settings.general || {}).safe_mode;
    var busyState = useState('');
    var busy = busyState[0], setBusy = busyState[1];
    var messageState = useState(null);
    var message = messageState[0], setMessage = messageState[1];
    var home = (window.RhythmSpeedBoot || {}).siteUrl || '/';
    var compare = home + (home.indexOf('?') === -1 ? '?' : '&') + 'rso_safe=1';

    var done = function (text) { setMessage({ status: 'success', text: text }); };
    var failed = function (e) { setMessage({ status: 'error', text: e.message }); };

    var level = function (name) {
      setBusy('level-' + name);
      props.api('/preset', { method: 'POST', data: { name: name } })
        .then(function (r) { props.onApplied(r.settings); done('Done. Rhythm Speed Optimizer now uses the ' + LEVELS.filter(function (l) { return l.name === name; })[0].title + ' level. Visitors see the change on their next page.'); })
        .catch(failed)
        .then(function () { setBusy(''); });
    };

    var clear = function () {
      setBusy('clear');
      Promise.resolve(props.onPurge('all'))
        .then(function () { done('The cache is cleared. The next visit to each page builds a fresh copy.'); })
        .catch(failed)
        .then(function () { setBusy(''); });
    };

    var unusedCss = !!((props.settings.assets || {}).unused_css || {}).enabled;

    var clearCss = function () {
      setBusy('css');
      props.api('/unused-css/clear', { method: 'POST' })
        .then(function () { done('Done. Each page\'s styles are prepared again over the next few minutes, as visitors open it.'); })
        .catch(failed)
        .then(function () { setBusy(''); });
    };

    var safe = function (on) {
      setBusy('safe');
      props.api('/settings', { method: 'POST', data: { general: { safe_mode: on } } })
        .then(function (r) {
          props.onApplied(r.settings);
          done(on ? 'Safe mode is on: visitors get your site without any Rhythm Speed Optimizer speed features. Turn it off again once the problem is sorted.' : 'Safe mode is off: Rhythm Speed Optimizer is speeding up your site again.');
        })
        .catch(failed)
        .then(function () { setBusy(''); });
    };

    return el('div', { className: 'rso-easy' },
      message && el(c.Notice, { status: message.status, onRemove: function () { setMessage(null); } }, message.text),
      safeMode && el(c.Notice, { status: 'warning', isDismissible: false }, 'Safe mode is on, so Rhythm Speed Optimizer is not speeding up your site right now.'),

      el(Health, { api: props.api }),
      el(SpeedHistory, { api: props.api }),

      el('section', { className: 'rso-easy__card' },
        el('h2', null, 'How hard should Rhythm Speed Optimizer work?'),
        current === 'custom' && el('p', { className: 'rso-note' }, 'Someone has fine-tuned the settings by hand, so none of these is selected. Choosing one replaces those changes (your exclusions are kept).'),
        props.dirty && el(c.Notice, { status: 'warning', isDismissible: false }, 'You have unsaved changes in Advanced. Save or discard them first.'),
        el('div', { className: 'rso-easy__levels' },
          LEVELS.map(function (l) {
            var active = l.name === current;
            return el('div', { key: l.name, className: 'rso-easy__level' + (active ? ' is-active' : '') },
              el('strong', null, l.title, active ? ' (in use)' : ''),
              el('p', null, l.text),
              !active && el(c.Button, { variant: l.name === 'recommended' ? 'primary' : 'secondary', isBusy: busy === 'level-' + l.name, disabled: !!busy || props.dirty, onClick: function () { level(l.name); } }, 'Use ' + l.title)
            );
          })
        )
      ),

      el('section', { className: 'rso-easy__card' },
        el('h2', null, 'Clear the cache'),
        el('p', null, 'Rhythm Speed Optimizer keeps ready-made copies of your pages so they open instantly. It refreshes a page by itself when you save it. Clear everything after changing something that appears on every page, such as the menu, header, footer or Divi Theme Options.'),
        el(c.Button, { variant: 'primary', isBusy: busy === 'clear', disabled: !!busy, onClick: clear }, 'Clear the whole cache'),
        unusedCss && el('p', { className: 'rso-easy__also' },
          'Pages still look wrong until someone scrolls? ',
          el(c.Button, { variant: 'link', isBusy: busy === 'css', disabled: !!busy, onClick: clearCss }, 'Prepare page styles again')
        )
      ),

      el('section', { className: 'rso-easy__card' },
        el('h2', null, 'Something looks wrong on the site?'),
        el('ol', { className: 'rso-easy__steps' },
          el('li', null,
            el('strong', null, 'Find out whether Rhythm Speed Optimizer is the cause. '),
            'Open your home page with Rhythm Speed Optimizer switched off, just for you: ',
            el('a', { href: compare, target: '_blank', rel: 'noopener noreferrer' }, 'open without Rhythm Speed Optimizer'),
            '. To check another page, add ', el('code', null, '?rso_safe=1'), ' to the end of its address. If it looks right that way, Rhythm Speed Optimizer is involved.'
          ),
          el('li', null,
            el('strong', null, 'Switch the speed features off for everyone while it gets fixed. '),
            'Visitors then get the site exactly as it is without Rhythm Speed Optimizer. Nothing is deleted, and you can switch back at any time.',
            el('div', { className: 'rso-easy__action' },
              el(c.Button, { variant: safeMode ? 'primary' : 'secondary', isDestructive: !safeMode, isBusy: busy === 'safe', disabled: !!busy, onClick: function () { safe(!safeMode); } }, safeMode ? 'Turn Rhythm Speed Optimizer back on' : 'Turn on Safe mode')
            )
          ),
          el('li', null,
            el('strong', null, 'Tell whoever looks after the site '),
            'which page it was and what looked wrong. They will find the details under Advanced, in Safety.'
          )
        )
      ),

      el('p', { className: 'rso-easy__more' },
        'Every individual setting is under ',
        el(c.Button, { variant: 'link', onClick: props.openAdvanced }, 'Advanced view'),
        '.'
      )
    );
  }

  // ------------------------------------------------------- Speed history

  var scoreColor = function (score) {
    return score >= 90 ? '#0a7d3c' : score >= 50 ? '#b26200' : '#c62828';
  };
  var seconds = function (ms) { return ms == null ? '–' : (ms / 1000).toFixed(1) + ' s'; };
  var millis = function (ms) { return ms == null ? '–' : Math.round(ms) + ' ms'; };
  var shift = function (cls) { return cls == null ? '–' : cls.toFixed(2); };
  var day = function (at) { return new Date(at * 1000).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }); };

  function ScoreCard(props) {
    var e = props.entry;
    if (!e) {
      return el('div', { style: { padding: '12px', border: '1px solid #dcdcde', borderRadius: '4px', minWidth: '220px' } },
        el('strong', null, props.label), el('p', { style: { margin: '8px 0 0', color: '#646970' } }, 'Not tested yet.'));
    }
    var f = e.field;
    return el('div', { style: { padding: '12px', border: '1px solid #dcdcde', borderRadius: '4px', minWidth: '220px', flex: '1' } },
      el('div', { style: { display: 'flex', alignItems: 'baseline', gap: '10px' } },
        el('strong', null, props.label),
        el('span', { style: { fontSize: '28px', fontWeight: 600, color: scoreColor(e.score) } }, e.score),
        el('span', { style: { color: '#646970' } }, '/ 100')),
      el('p', { style: { margin: '6px 0', color: '#646970' } }, 'Tested ' + day(e.at) + (e.version ? ' · plugin ' + e.version : '')),
      el('p', { style: { margin: '4px 0' } }, 'Main image appears (LCP): ', el('strong', null, seconds(e.lab.lcp)),
        ' · Layout shift (CLS): ', el('strong', null, shift(e.lab.cls)),
        ' · Blocking time: ', el('strong', null, millis(e.lab.tbt))),
      f && el('p', { style: { margin: '4px 0', color: '#1d2327' } },
        'Real visitors' + (f.scope === 'site' ? ' (whole site)' : '') + ': LCP ', el('strong', null, seconds(f.lcp)),
        ' · INP ', el('strong', null, millis(f.inp)),
        ' · CLS ', el('strong', null, shift(f.cls))));
  }

  function ScoreBars(props) {
    var items = props.history.filter(function (e) { return e.strategy === props.strategy; }).slice(-12);
    if (items.length < 2) {
      return null;
    }
    var w = 22, gap = 6, h = 60;
    return el('div', null,
      el('p', { style: { margin: '12px 0 4px', color: '#646970' } }, props.label + ', last ' + items.length + ' tests'),
      el('svg', { width: items.length * (w + gap), height: h + 18, role: 'img', 'aria-label': props.label + ' scores: ' + items.map(function (e) { return e.score; }).join(', ') },
        items.map(function (e, i) {
          var bh = Math.max(2, Math.round(e.score / 100 * h));
          return el('g', { key: i },
            el('title', null, day(e.at) + ': ' + e.score),
            el('rect', { x: i * (w + gap), y: h - bh, width: w, height: bh, rx: 2, fill: scoreColor(e.score) }),
            el('text', { x: i * (w + gap) + w / 2, y: h + 14, textAnchor: 'middle', fontSize: '11', fill: '#50575e' }, e.score));
        })));
  }

  function SpeedHistory(props) {
    var _r = useState(null), report = _r[0], setReport = _r[1];
    var _b = useState(''), busy = _b[0], setBusy = _b[1];
    var _e = useState(''), error = _e[0], setError = _e[1];

    var load = function () {
      props.api('/speed').then(setReport).catch(function (e) { setError(e.message); });
    };
    useEffect(load, []);

    var test = function (strategy) {
      setBusy(strategy);
      setError('');
      props.api('/speed', { method: 'POST', data: { strategy: strategy } })
        .then(function (r) { setReport(r.report); })
        .catch(function (e) { setError(e.message); })
        .then(function () { setBusy(''); });
    };

    var latest = (report && report.latest) || {};
    var history = (report && report.history) || [];

    return el(c.PanelBody, { title: 'Speed (Google PageSpeed)', initialOpen: true },
      el('p', { style: { marginTop: 0 } }, 'The home page is tested by Google once a week, on a phone and on a computer. 90 or more is good; under 50 needs work. Scores move a few points between tests even when nothing changed.'),
      error && el(c.Notice, { status: 'error', isDismissible: false }, 'The test could not run: ' + error),
      report && report.enabled === false && el(c.Notice, { status: 'info', isDismissible: false }, 'Weekly tests are switched off (Housekeeping tab). You can still test now.'),
      report && report.has_key === false && el(c.Notice, { status: 'warning', isDismissible: false }, 'Add a free Google PageSpeed key in Advanced → Housekeeping → Weekly speed test. Without one, Google refuses most tests.'),
      el('div', { style: { display: 'flex', gap: '12px', flexWrap: 'wrap' } },
        el(ScoreCard, { label: 'Phone', entry: latest.mobile }),
        el(ScoreCard, { label: 'Computer', entry: latest.desktop })),
      el(ScoreBars, { history: history, strategy: 'mobile', label: 'Phone' }),
      el('div', { style: { display: 'flex', gap: '8px', marginTop: '12px' } },
        el(c.Button, { variant: 'secondary', isBusy: busy === 'mobile', disabled: !!busy, onClick: function () { test('mobile'); } }, busy === 'mobile' ? 'Testing… (up to a minute)' : 'Test on a phone now'),
        el(c.Button, { variant: 'tertiary', isBusy: busy === 'desktop', disabled: !!busy, onClick: function () { test('desktop'); } }, busy === 'desktop' ? 'Testing…' : 'Test on a computer now')));
  }

  // ------------------------------------------------ Shared exclusion lists

  function SharedLists(props) {
    var g = props.settings.general || {};
    var _r = useState(null), report = _r[0], setReport = _r[1];
    var _b = useState(false), busy = _b[0], setBusy = _b[1];
    var _m = useState(null), message = _m[0], setMessage = _m[1];

    useEffect(function () { props.api('/lists').then(setReport).catch(function () {}); }, []);

    var refresh = function () {
      setBusy(true);
      props.api('/lists', { method: 'POST' })
        .then(function (r) {
          setReport(r.report);
          setMessage(r.result.ok
            ? { status: 'success', text: r.result.changed ? 'Updated. The cache was cleared so pages use the new lists.' : 'Already up to date.' }
            : { status: 'warning', text: 'Could not fetch the lists (' + r.result.error + '). The copy in use stays.' });
        })
        .catch(function (e) { setMessage({ status: 'error', text: e.message }); })
        .then(function () { setBusy(false); });
    };

    var counts = (report && report.counts) || {};

    return el(Fragment, null,
      el(c.PanelBody, { title: 'Shared exclusion lists', initialOpen: true },
        el(c.ToggleControl, {
          label: 'Use the shared lists',
          help: 'Once a day the site fetches a short list from the plugin\'s repository: scripts that must never be delayed (cookie banners, call tracking), images that must not be lazy-loaded, and CSS classes the unused-CSS step must keep. It fixes problems on every site without an update. It can only exclude more, never optimize more.',
          checked: g.remote_lists !== false,
          onChange: function (v) { props.update('general', 'remote_lists', v); },
        }),
        message && el(c.Notice, { status: message.status, onRemove: function () { setMessage(null); } }, message.text),
        report && el('p', null,
          (report.using === 'fetched' ? 'Fetched ' + day(report.fetched) : 'Built-in copy (not fetched yet)') +
          (report.version ? ', version ' + report.version : '') + ': ' +
          (counts.delay_js || 0) + ' scripts, ' + (counts.lazy_load || 0) + ' images, ' + (counts.unused_css || 0) + ' CSS classes.'),
        el(c.Button, { variant: 'secondary', isBusy: busy, disabled: busy || g.remote_lists === false, onClick: refresh }, 'Check for new lists now')),
      el(c.PanelBody, { title: 'Weekly speed test', initialOpen: false },
        el(c.ToggleControl, {
          label: 'Test the home page with Google PageSpeed every week',
          help: 'Results appear on the Dashboard and in the Easy view.',
          checked: g.speed_history !== false,
          onChange: function (v) { props.update('general', 'speed_history', v); },
        }),
        el(c.TextControl, {
          label: 'Google PageSpeed key',
          type: 'password',
          autoComplete: 'off',
          value: g.psi_key || '',
          onChange: function (v) { props.update('general', 'psi_key', v.trim()); },
          help: el(Fragment, null,
            'Google needs a free key for these tests. Get one at ',
            el('a', { href: 'https://developers.google.com/speed/docs/insights/v5/get-started#APIKey', target: '_blank', rel: 'noopener noreferrer' }, 'Google PageSpeed: Get a key'),
            ' (one key covers all your sites, 25,000 tests a day), paste it here and save. It is left out of settings exports.'),
        })));
  }

  window.RhythmSpeedPanels = { Preload: Preload, Housekeeping: Housekeeping, PresetBar: PresetBar, HeroDetection: HeroDetection, EasyHome: EasyHome, SpeedHistory: SpeedHistory, SharedLists: SharedLists };
})();
