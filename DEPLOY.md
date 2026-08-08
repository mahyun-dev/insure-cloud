# InsureCloud — 닷홈(Dothome) 배포 가이드

## 1. 사전 준비

닷홈 계정에서 아래 항목을 먼저 확인하세요.

- PHP 8.0 이상 (닷홈 제어판 → PHP 설정에서 확인)
- MySQL 5.7 이상 (제어판 → DB 관리에서 DB 및 계정 생성)
- 파일 업로드 허용 크기 (기본 제한 있을 수 있음 — .htaccess에서 php_value로 증가)

## 2. 파일 업로드

### 방법 A — FTP (추천)
1. FileZilla 또는 닷홈 파일 관리자 사용
2. 이 프로젝트 전체를 `/html/` (또는 도메인 루트) 에 업로드
3. 폴더 구조 확인:
   ```
   /html/
   ├── index.html
   ├── index.php
   ├── manifest.json
   ├── sw.js
   ├── share.php
   ├── config/
   │   ├── .htaccess              ← deny from all (저장소에 포함됨)
   │   ├── config.php             ← 버전 관리 대상 (비밀정보 없음)
   │   ├── config.local.example.php
   │   └── config.local.php       ← DB 접속정보/보안키 (설치 마법사가 생성, 저장소 추적 제외)
   ├── api/
   ├── src/
   ├── database/
   ├── setup/
   ├── assets/
   └── uploads/           ← PHP가 쓰기 권한 필요
   ```

### 방법 B — ZIP 업로드
닷홈 파일 관리자에서 ZIP 파일 업로드 후 압축 해제

## 3. 폴더 권한 설정

FTP 클라이언트에서 권한(chmod) 설정:

| 폴더/파일 | 권한 | 이유 |
|---|---|---|
| `uploads/` | 750 또는 755 | PHP 파일 쓰기 필요 |
| `config/config.local.php` | 600 | 비밀정보 포함 |
| 그 외 PHP 파일 | 644 | 기본값 |
| 디렉토리 | 755 | 기본값 |

## 4. 데이터베이스 설정

### 닷홈 제어판에서 DB 생성
1. 제어판 → MySQL → DB 추가
2. DB 이름, 사용자명, 비밀번호 메모

### 웹 설치 마법사 실행
```
https://yourdomain.dothome.co.kr/setup/
```
- DB 정보 입력 → 설치 클릭
- 자동으로 `config/config.local.php` 생성(DB 접속정보 + 랜덤 보안키) 및 테이블 생성

> **수동 설치 시**: `database/schema.sql`을 phpMyAdmin에서 실행

## 5. 수동 설정 (설치 마법사 사용 안 할 때)

비밀정보는 `config/config.php` 가 아니라 **`config/config.local.php`** 에 넣습니다.
`config/config.local.example.php` 를 복사해 아래 값을 입력하세요:

```php
define('DB_HOST', 'localhost');
define('DB_NAME', '닷홈_DB명');
define('DB_USER', '닷홈_DB사용자');
define('DB_PASS', '비밀번호');
define('APP_URL', 'https://yourdomain.dothome.co.kr');
define('APP_DEBUG', false);

// 반드시 변경! 64자 이상 랜덤 문자열
define('JWT_SECRET', 'YOUR_RANDOM_SECRET_HERE');
define('STORAGE_KEY', 'YOUR_RANDOM_KEY_HERE');
```

환경변수(`IC_DB_PASS`, `IC_JWT_SECRET`, `IC_STORAGE_KEY`, `IC_APP_URL`, `IC_APP_DEBUG`)로 설정해도 됩니다.
`JWT_SECRET` / `STORAGE_KEY` 가 미설정이면 API 가 500을 반환하고 동작하지 않습니다.
(예상 가능한 키로 토큰이 위조되는 것을 막기 위함)

보안키 생성 방법:
```bash
php -r "echo bin2hex(random_bytes(32));"
```
```sql
-- phpMyAdmin SQL 탭
SELECT HEX(RANDOM_BYTES(32));
```

## 6. PWA 아이콘 생성

```
https://yourdomain.dothome.co.kr/setup/make_icons.php
```
페이지 접속 후 "아이콘 생성하기" 클릭 → `assets/icons/` 에 PNG 파일 생성

> 설치가 이미 완료된 상태라면 `setup/` 은 404로 차단됩니다. 아래 7번 잠금 해제 방법을 보세요.

## 7. setup 폴더 보안 처리

`setup/` 의 도구(설치 마법사, 관리자 재설정, 아이콘 생성기)는 인증 없이 설정 파일을 덮어쓰거나
관리자 계정을 만들 수 있습니다. 그래서 **설치가 끝나면 `setup/guard.php` 가 자동으로 404로 차단**합니다.

설치 이후에 다시 사용해야 한다면 FTP/파일관리자로 잠금 해제 파일을 만들어야 합니다.

```bash
# 잠금 해제: 빈 파일 생성
config/setup.unlock

# 사용이 끝나면 반드시 삭제
rm config/setup.unlock
```

가장 안전한 방법은 여전히 `setup/` 폴더를 서버에서 완전히 삭제하는 것입니다.

## 8. HTTPS 설정 (닷홈 무료 SSL)

닷홈 제어판 → 도메인 → SSL 인증서 발급 → Let's Encrypt 무료 SSL 적용

`.htaccess` 파일에 이미 `HTTPS 강제 리다이렉트` 주석이 있으므로 필요 시 활성화:
```apache
RewriteCond %{HTTPS} off
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
```

## 9. 첫 접속 확인

1. `https://yourdomain.dothome.co.kr` 접속
2. 회원가입 → 로그인
3. 파일 업로드 테스트
4. 모바일에서 홈 화면 추가 (PWA)

## 10. 배포 체크리스트

- [ ] DB 생성 및 설치 마법사 실행
- [ ] `JWT_SECRET` 변경 (64자 이상 랜덤)
- [ ] `STORAGE_KEY` 변경
- [ ] `APP_DEBUG` 가 false 인지 확인
- [ ] `config/config.local.php` 권한 600 확인
- [ ] `uploads/` 폴더 쓰기 권한 (755)
- [ ] `setup/` 폴더 삭제 (또는 `config/setup.unlock` 이 없는지 확인)
- [ ] HTTPS 설정
- [ ] PWA 아이콘 생성
- [ ] 모바일에서 파일 업로드/다운로드 테스트
- [ ] 2FA 등록 테스트 (Google Authenticator)

## 문제 해결

### 파일 업로드 실패
- `uploads/` 폴더 권한 755 확인
- `.htaccess`의 `php_value upload_max_filesize` 값 확인
- PHP 오류 로그 확인: 닷홈 제어판 → 로그

### 로그인 후 바로 튕김
- `config/config.local.php`의 `APP_URL` 확인 (트레일링 슬래시 없이)
- DB 연결 확인

### API 404 오류
- `.htaccess`의 `mod_rewrite` 활성화 확인
- Apache `AllowOverride All` 설정 확인 (닷홈은 기본 지원)
