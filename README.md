Catpow Uploader
===

<img src="https://img.shields.io/badge/PHP-8.0-45A?logo=php"> 

Upload files via ftp|sfpt by static|dynamic fileset.


Install
--

 ```command
git clone --recursive https://github.com/synchrovision/catpow-uploader.git _uploader
 ```

or

 ```command
git submodule add https://github.com/synchrovision/catpow-uploader.git _uploader
 ```

Setup
--

create .env file in _uploader directory or directory that was installed catpow-uploader.  
Then write ftp host, user, password on it, like bellow.

```env
FTP_HOST="YOUR FTP HOST"
FTP_USER="YOUR USER NAME"
FTP_PASSWORD="YOUR PASSWORD"
FTP_ROOT_PATH="YOUR ROOT PATH"
```
Or, if you use SFTP and pem, write like bellow.

```env
SFTP_HOST="YOUR FTP HOST"
SFTP_USER="YOUR USER NAME"
SFTP_PASSWORD="YOUR PASSWORD"
SFTP_ROOT_PATH="YOUR ROOT PATH"
SFTP_PEM="PATH TO YOUR PEM FILE"
```

If you use another FTP connection for testup, create .env.test file like same.

### HTTP CONNECT proxy

Set `FTP_PROXY` or `SFTP_PROXY` in the same `.env` (or `.env.test`) as the
connection settings. Both upload and download use the proxy. Omit the setting
or leave it empty to keep the existing direct connection.

```env
FTP_PROXY="http://proxy.example.com:8080"
FTP_PROXY_USER="proxy-user"
FTP_PROXY_PASSWORD="proxy-password"
FTP_PROXY_TIMEOUT=30

SFTP_PROXY="http://proxy.example.com:8080"
SFTP_PROXY_USER="proxy-user"
SFTP_PROXY_PASSWORD="proxy-password"
SFTP_PROXY_TIMEOUT=30
```

Proxy credentials are optional (HTTP Basic authentication); keep them in the
separate settings rather than in the URL. The default proxy port is 8080 and
the default connection timeout is 30 seconds. FTP also uses this timeout to
detect stalled transfers. HTTP CONNECT is supported; SOCKS, HTTPS proxy URLs,
and FTP gateway login conventions are not supported. Proxy failures stop the
operation without falling back to a direct connection.

FTP proxy connections require the PHP `curl` extension and passive mode.
The proxy must permit CONNECT to the FTP control port **and** the server's
passive data ports. Uploads, deletion entries (`- path/to/file`), downloads,
and recursive directory downloads (using MLSD) are supported. `FTP_ROOT_PATH`
may be relative to the login directory or absolute. As with existing direct
connections, uploads default to explicit FTPS and downloads default to plain
FTP; set `FTP_SSL=on` or `FTP_SSL=off` explicitly to use the same choice for
both. Proxied FTPS verifies the server certificate using cURL's CA settings.

SFTP retains the existing password and PEM key authentication. The proxy must
permit CONNECT to `SFTP_PORT` (22 by default).

Usage
--

### Create Fileset

First, create fileset that listed files you want to upload.  
There's 5 way to create fileset.

#### 1. Via CLI, with files.

Execute record.php with filesetname you like as first argument, file path you want to upload as second.

```command
php record.php filesetname path/to/file1.php
```
You can register multiple file at once.

```command
php record.php filesetname path/to/file1.php path/to/file2.php path/to/file3.php ....
```

#### 2. Via CLI, with GitHub issue.

Catpow-uploader will search git repository from its ancestors, get it from nearest.

```command
php record.php filesetname #1
```

You can omit filesetname. If you do so, issue number (eg:#1) would be used as filesetname.

```command
php record.php #1
```

If you want to register files from nested git repository,
give path to the repository as argument 3.
If you do so, you cannot omit filesetname.


```command
php record.php filesetname #1 path/to/repository
```


#### 3. Via CLI, with GitHub commit.

You can also create fileset from commit.

```command
php record.php filesetname commitID
```

Same as creating from issue, you can extract commit from nested git repository.

```command
php record.php filesetname commitID path/to/repository
```

#### 4. Create static fileset in fileset directory.

Creating fileset via cli only means generate list of file with plain text file in fileset directory.
You can create or edit it directly.

```text
mypage/index.html
mypage/image/image1.jpg
mypage/css/style.css
mypage/js/script.css
```


#### 5. Create dynamic fileset in fileset directory.

If Catpow-uploader found php file with filesetname in fileset directory, Catpow-uploader use its return value as fileset.

```php 
return glob(ABSPATH.'/news/*.json');
```

### Upload Fileset

To upload files listed in fileset, execute upload.php with the filesetname as first argument.

```command
php upload.php filesetname
```

To upload with setting in .env.test.

```command
php testup.php filesetname
```

Environment
--

Require PHP 8.0 CLI

Proxy integration tests (PHP with curl and Python 3.9+):

```command
python3 tests/proxy_integration.py
```

The tests use temporary files and loopback-only mock servers. They cover FTP
file operations and HTTP CONNECT handoff to phpseclib; they do not perform a
full SSH authentication or a successful FTPS handshake.
