document.addEventListener('DOMContentLoaded', () => {
  const inventorySearch = document.getElementById('inventory-search');
  const inventoryStatus = document.getElementById('inventory-status');
  const inventoryItems = Array.from(document.querySelectorAll('.inventory-item'));
  function filterInventory() {
    const term = inventorySearch ? inventorySearch.value.trim().toLowerCase() : '';
    const status = inventoryStatus ? inventoryStatus.value : '';
    inventoryItems.forEach(item => {
      const matchesText = !term || (item.dataset.search || '').includes(term);
      const matchesStatus = !status || item.dataset.status === status;
      item.hidden = !(matchesText && matchesStatus);
    });
  }
  if (inventorySearch) inventorySearch.addEventListener('input', filterInventory);
  if (inventoryStatus) inventoryStatus.addEventListener('change', filterInventory);

  const customerRefreshStatus = document.getElementById('customer-refresh-status');
  if (customerRefreshStatus && window.MEDIMAP_CUSTOMER_POLL) {
    window.setInterval(() => {
      fetch('messages.php?poll=1', {headers: {'Accept': 'application/json'}})
        .then(response => {
          if (!response.ok) throw new Error('Could not check for new replies.');
          return response.json();
        })
        .then(data => {
          if (data.unread > 0) {
            const active = document.activeElement;
            if (active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) {
              customerRefreshStatus.textContent = 'A new pharmacy reply is available. Finish your message, then refresh this page.';
              return;
            }
            window.location.reload();
          }
        })
        .catch(() => {
          customerRefreshStatus.textContent = 'Automatic reply checking is temporarily unavailable. Refresh this page to check for replies.';
        });
    }, 10000);
  }

  const inboxRefreshStatus = document.getElementById('inbox-refresh-status');
  if (inboxRefreshStatus && Number.isInteger(window.MEDIMAP_PHARMACY_POLL)) {
    const displayedLatestId = window.MEDIMAP_PHARMACY_POLL;
    window.setInterval(() => {
      fetch('pharmacy_messages.php?poll=1', {headers: {'Accept': 'application/json'}})
        .then(response => {
          if (!response.ok) throw new Error('Could not check for new customer requests.');
          return response.json();
        })
        .then(data => {
          if (data.latest_id > displayedLatestId) {
            const active = document.activeElement;
            if (active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) {
              inboxRefreshStatus.textContent = 'New customer requests arrived. Finish your reply, then refresh this page.';
              return;
            }
            window.location.reload();
          }
        })
        .catch(() => {
          inboxRefreshStatus.textContent = 'Automatic inbox refresh is temporarily unavailable. Refresh this page to check for requests.';
        });
    }, 10000);
  }

  const points = Array.isArray(window.MEDIMAP_POINTS) ? window.MEDIMAP_POINTS : [];
  const mapEl = document.getElementById('map');
  let map = null, markers = [], userMarker = null, userLocation = null;

  function initializeMap() {
    if (!mapEl || map || !window.L) return;
    map = L.map('map').setView([13.3409, 77.1010], 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19, attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);
    points.forEach(p => {
      if (validCoordinates(p.lat, p.lng)) {
        const marker = L.marker([p.lat, p.lng]).addTo(map).bindPopup(
          `<strong>${escapeHtml(p.name)}</strong><br>${escapeHtml(p.address)}`
        );
        markers.push({p, marker});
      }
    });
    if (markers.length) {
      const group = L.featureGroup(markers.map(m => m.marker));
      map.fitBounds(group.getBounds().pad(0.18), {maxZoom: 14});
    }
    if (userLocation) showUserLocation();
  }

  let mapLibraryPromise = null;
  function loadMapLibrary() {
    if (window.L) return Promise.resolve();
    if (mapLibraryPromise) return mapLibraryPromise;

    mapLibraryPromise = Promise.all([
      new Promise((resolve, reject) => {
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
        link.onload = resolve;
        link.onerror = () => reject(new Error('Could not load map styles.'));
        document.head.appendChild(link);
      }),
      new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
        script.onload = resolve;
        script.onerror = () => reject(new Error('Could not load the map library.'));
        document.head.appendChild(script);
      })
    ]).then(() => initializeMap()).catch(error => {
      mapLibraryPromise = null;
      const status = document.getElementById('location-status');
      if (status) status.textContent = error.message + ' You can still use the search and directions links.';
    });
    return mapLibraryPromise;
  }

  if (mapEl) {
    if ('IntersectionObserver' in window) {
      const observer = new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) {
          observer.disconnect();
          loadMapLibrary();
        }
      }, {rootMargin: '300px'});
      observer.observe(mapEl);
    } else {
      loadMapLibrary();
    }
  }

  document.querySelectorAll('.show-on-map').forEach(btn => {
    btn.addEventListener('click', () => {
      const card = btn.closest('.pharmacy-card');
      const lat = Number(card?.dataset.lat), lng = Number(card?.dataset.lng);
      const name = card?.dataset.name || 'Pharmacy';
      if (card.dataset.lat && card.dataset.lng && validCoordinates(lat, lng)) {
        loadMapLibrary().then(() => {
          if (!map) return;
          map.setView([lat,lng], 16);
          const item = markers.find(m => m.p.name === name);
          if (item) item.marker.openPopup();
          else L.marker([lat,lng]).addTo(map).bindPopup(escapeHtml(name)).openPopup();
          mapEl.scrollIntoView({behavior:'smooth',block:'center'});
        });
      } else {
        const status = document.getElementById('location-status');
        if (status) status.textContent = 'This listing has no coordinates yet. Use Get directions to search for it on the map.';
      }
    });
  });

  const locate = document.getElementById('locate-me');
  const status = document.getElementById('location-status');
  if (locate) locate.addEventListener('click', () => {
    if (!navigator.geolocation) { if(status) status.textContent = 'Geolocation is not supported by this browser.'; return; }
    if(status) status.textContent = 'Requesting your location…';
    navigator.geolocation.getCurrentPosition(position => {
      const location = {lat:position.coords.latitude,lng:position.coords.longitude};
      if (!validCoordinates(location.lat, location.lng)) {
        if (status) status.textContent = 'Your device returned an invalid location. Try again or search by city.';
        return;
      }

      const params = new URLSearchParams(window.location.search);
      if (params.get('q') || params.get('city')) {
        try {
          sessionStorage.setItem('medimap-pending-location', JSON.stringify(location));
        } catch {
          if (status) status.textContent = 'Could not save your location for this page. Clear the medicine and city search filters, then try again.';
          return;
        }
        if (status) status.textContent = 'Location found. Clearing search filters to find all nearby pharmacies…';
        window.location.assign('index.php?nearby=1');
        return;
      }

      applyLocation(location);
    }, error => {
      if (!status) return;
      if (error.code === 1) status.textContent = 'Location permission was denied. Allow location access in your browser settings, or search by city.';
      else if (error.code === 2) status.textContent = 'Your device could not determine your location. Check that location services are on, then try again.';
      else if (error.code === 3) status.textContent = 'Location lookup timed out. Check your device location settings and try again.';
      else status.textContent = 'Could not get your location. Try again or search by city.';
    }, {enableHighAccuracy:false, timeout:15000, maximumAge:60000});
  });

  function applyLocation(location) {
    if (!validCoordinates(location.lat, location.lng)) {
      if (status) status.textContent = 'Your device returned an invalid location. Try again or search by city.';
      return;
    }
    userLocation = location;
    const cards = Array.from(document.querySelectorAll('.pharmacy-card'));
    const cardDistances = new Map();
    cards.forEach(card => {
      const lat = parseFloat(card.dataset.lat), lng = parseFloat(card.dataset.lng);
      const out = card.querySelector('.distance');
      if (card.dataset.lat && card.dataset.lng && validCoordinates(lat, lng)) {
        const distance = distanceKm(userLocation.lat, userLocation.lng, lat, lng);
        cardDistances.set(card, distance);
        if (out) out.textContent = '· ' + distance.toFixed(1) + ' km away';
      } else {
        cardDistances.set(card, null);
        if (out) out.textContent = '';
      }
    });
    cards.sort((a, b) => {
      const distanceA = cardDistances.get(a), distanceB = cardDistances.get(b);
      if (distanceA === null) return distanceB === null ? 0 : 1;
      if (distanceB === null) return -1;
      return distanceA - distanceB;
    });
    const list = document.querySelector('.pharmacy-list');
    if (list) cards.forEach(card => list.appendChild(card));
    if (map) showUserLocation();
    if (!status) return;
    if (!cards.length) status.textContent = 'Location found, but no approved pharmacies are listed yet.';
    else if (!cards.some(card => cardDistances.get(card) !== null)) status.textContent = 'Location found, but pharmacy listings have no map coordinates yet. Search by city or ask an administrator to add coordinates.';
    else status.textContent = 'Pharmacies with coordinates are sorted nearest first by straight-line distance. Coordinates may be approximate.';
  }

  const params = new URLSearchParams(window.location.search);
  if (params.get('nearby') === '1') {
    const pendingLocation = sessionStorage.getItem('medimap-pending-location');
    sessionStorage.removeItem('medimap-pending-location');
    window.history.replaceState(null, '', window.location.pathname);
    if (pendingLocation) {
      try {
        applyLocation(JSON.parse(pendingLocation));
      } catch {
        if (status) status.textContent = 'Could not restore your location. Tap “Find pharmacies near my location” to try again.';
      }
    } else if (status) {
      status.textContent = 'Search filters were cleared. Tap “Find pharmacies near my location” to sort all pharmacies by distance.';
    }
  }

  function showUserLocation() {
    if (!map || !userLocation) return;
    map.setView([userLocation.lat,userLocation.lng], 13);
    if(userMarker) userMarker.remove();
    userMarker = L.circleMarker([userLocation.lat,userLocation.lng], {radius:8,color:'#fff',weight:3,fillColor:'#2563eb',fillOpacity:1}).addTo(map).bindPopup('Your current location');
  }

  function distanceKm(lat1,lon1,lat2,lon2) {
    const r = Math.PI/180, dLat=(lat2-lat1)*r, dLon=(lon2-lon1)*r;
    const a=Math.sin(dLat/2)**2+Math.cos(lat1*r)*Math.cos(lat2*r)*Math.sin(dLon/2)**2;
    return 6371*2*Math.atan2(Math.sqrt(a),Math.sqrt(1-a));
  }
  function validCoordinates(lat, lng) {
    return Number.isFinite(lat) && Number.isFinite(lng) &&
      lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180;
  }
  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }
});
