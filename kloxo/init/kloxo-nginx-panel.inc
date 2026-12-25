# KloxoNext - panel server body, shared by the main server (kloxo-nginx.conf) and the
# per-domain certificate servers (kloxo-nginx-sni.conf, lib/php/panelssllib.php).
# Replaced on every update: to customize, copy it into init/custom.kloxo-nginx.conf.base.

	root /usr/local/lxlabs/kloxo/httpdocs;
	index index.php index.html index.htm;

	add_header X-Content-Type-Options "nosniff" always;
	add_header X-Frame-Options "SAMEORIGIN" always;
	add_header Referrer-Policy "same-origin" always;
	add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;

	# block shellshock / httpoxy (former Hiawatha UrlToolkit rules)
	if ($http_user_agent ~ "\(\)\s*\{") { return 403; }
	if ($http_referer ~ "\(\)\s*\{") { return 403; }
	fastcgi_param HTTP_PROXY "";

	error_page 401 /error/401.html;
	error_page 403 /error/403.html;
	error_page 404 /error/404.html;
	error_page 400 /error/400.html;
	error_page 429 /error/429.html;
	error_page 500 /error/500.html;
	error_page 501 /error/501.html;
	error_page 502 /error/502.html;
	error_page 503 /error/503.html;
	error_page 504 /error/504.html;

	# KloxoNext - site preview (/sitepreview/<domain>/...): its own route, so the page
	# keeps the status of the site (it was served as the 404 error page, always 404)
	location ^~ /sitepreview/ {
		include /etc/nginx/fastcgi_params;
		fastcgi_param SCRIPT_FILENAME $document_root/theme/lbin/sitepreview.php;
		fastcgi_param SCRIPT_NAME /theme/lbin/sitepreview.php;
		fastcgi_param HTTPS $https if_not_empty;
		fastcgi_param HTTP_SCHEME $scheme;
		fastcgi_read_timeout 120;
		fastcgi_pass kloxo_panel;
	}

	location ^~ /.well-known/acme-challenge/ {
		alias /var/run/acme/acme-challenge/;
		default_type text/plain;
	}

	# never expose internal data
	location ~ /\.(?!well-known) { deny all; }
	location ~* \.(inc|sql|log|bak|db|pass|ini)$ { deny all; }
	# KloxoNext - keys and certificates are never web content; theme/filecore is read by the panel only
	location ~* \.(pem|key|crt|csr|p12|pfx)$ { deny all; }
	location ^~ /theme/filecore/ { deny all; }

	location ~* \.(css|js|gif|ico|jpe?g|png|svg|webp|woff2?|ttf|otf|eot|map)$ {
		expires 7d;
		access_log off;
		try_files $uri =404;
	}

	# Third-party applications - newest PHP, unprivileged user
	# KloxoNext - web terminal (ttyd, kloxo-terminal.service); sessions need a panel token
	location ^~ /terminal/ {
		proxy_pass http://127.0.0.1:7681;
		proxy_http_version 1.1;
		proxy_set_header Upgrade $http_upgrade;
		proxy_set_header Connection "upgrade";
		proxy_set_header Host $http_host;
		proxy_set_header X-Forwarded-For $remote_addr;
		proxy_read_timeout 1d;
		proxy_send_timeout 1d;
		proxy_buffering off;
	}

	location ^~ /thirdparty/ {
		location ~ \.php(/|$) {
			fastcgi_split_path_info ^(.+?\.php)(/.*)$;
			try_files $fastcgi_script_name =404;
			include /etc/nginx/fastcgi_params;
			fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
			fastcgi_param PATH_INFO $fastcgi_path_info;
			fastcgi_param HTTPS $https if_not_empty;
			fastcgi_param HTTP_SCHEME $scheme;
			fastcgi_read_timeout 3600;
			fastcgi_pass kloxo_apps;
		}
	}

	# KloxoNext - REST API (lib/html/apiv1lib.php); its log is log/api.log
	location ^~ /api/v1/ {
		access_log off;
		client_max_body_size 64k;
		include /etc/nginx/fastcgi_params;
		fastcgi_param SCRIPT_FILENAME $document_root/api/v1/index.php;
		fastcgi_param SCRIPT_NAME /api/v1/index.php;
		fastcgi_param HTTPS $https if_not_empty;
		fastcgi_param HTTP_SCHEME $scheme;
		fastcgi_read_timeout 600;
		fastcgi_pass kloxo_panel;
	}

	# the old API and the one-time login links: their address may hold a password or a code,
	# never in the access log (requests of the API: log/api.log)
	location ~ ^/((bin/|lbin/)?webcommand|api/index|api/login)\.php$ {
		access_log off;
		include /etc/nginx/fastcgi_params;
		fastcgi_param SCRIPT_FILENAME $document_root$uri;
		fastcgi_param HTTPS $https if_not_empty;
		fastcgi_param HTTP_SCHEME $scheme;
		fastcgi_read_timeout 600;
		fastcgi_pass kloxo_panel;
	}

	location ~ \.php(/|$) {
		fastcgi_split_path_info ^(.+?\.php)(/.*)$;
		try_files $fastcgi_script_name =404;
		include /etc/nginx/fastcgi_params;
		fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
		fastcgi_param PATH_INFO $fastcgi_path_info;
		fastcgi_param HTTPS $https if_not_empty;
		fastcgi_param HTTP_SCHEME $scheme;   # set by Hiawatha, used by redirect.php
		fastcgi_read_timeout 3600;
		fastcgi_buffers 16 32k;
		fastcgi_buffer_size 64k;
		fastcgi_pass kloxo_panel;
	}

	location / {
		try_files $uri $uri/ =404;
	}
