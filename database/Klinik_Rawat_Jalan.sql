/*==============================================================*/
/* DBMS name:      MySQL 5.0                                    */
/* Created on:     08/12/2026 11.58.44                          */
/*==============================================================*/


SET FOREIGN_KEY_CHECKS=0;

drop table if exists akun;

drop table if exists antrian;

drop table if exists dokter;

drop table if exists golongan_obat;

drop table if exists jadwal_praktik;

drop table if exists kunjungan;

drop table if exists log_aktivitas;

drop table if exists obat;

drop table if exists pasien;

drop table if exists pembayaran;

drop table if exists poli;

drop table if exists resep;

drop table if exists resep_detail;

drop table if exists role;

drop table if exists telepon_pasien;

/*==============================================================*/
/* Table: akun                                                  */
/*==============================================================*/
create table akun
(
   ID_AKUN              int not null auto_increment,
   ID_ROLE              int not null,
   USERNAME             varchar(50) not null,
   PASSWORD             varchar(255) not null,
   NAMA_LENGKAP         varchar(100) not null,
   primary key (ID_AKUN),
   unique key AK_AK_USERNAME (USERNAME)
) engine=InnoDB default charset=utf8mb4;

alter table akun comment 'akun pengguna sistem';

/*==============================================================*/
/* Table: antrian                                               */
/*==============================================================*/
create table antrian
(
   ID_ANTRIAN           int not null auto_increment,
   ID_AKUN              int,
   NO_RM                varchar(15) not null,
   ID_POLI              int not null,
   NOMOR_ANTRIAN        varchar(10) not null,
   TANGGAL_ANTRIAN      date not null,
   WAKTU_AMBIL          time not null,
   STATUS_ANTRIAN       varchar(20) not null,
   primary key (ID_ANTRIAN)
) engine=InnoDB default charset=utf8mb4;

alter table antrian comment 'antrian pasien per poli';

/*==============================================================*/
/* Table: dokter                                                */
/*==============================================================*/
create table dokter
(
   ID_DOKTER            int not null auto_increment,
   ID_POLI              int not null,
   SIP                  varchar(30) not null,
   NAMA_DOKTER          varchar(100) not null,
   JENIS_KELAMIN        char(1) not null,
   SPESIALISASI         varchar(100) not null,
   NO_TELEPON           varchar(15) not null,
   BIAYA_JASA           decimal(12,2) not null,
   primary key (ID_DOKTER),
   unique key AK_AK_SIP (SIP)
) engine=InnoDB default charset=utf8mb4;

alter table dokter comment 'Data dokter, tiap dokter di satu poli';

/*==============================================================*/
/* Table: golongan_obat                                         */
/*==============================================================*/
create table golongan_obat
(
   ID_GOLONGAN          int not null auto_increment,
   NAMA_GOLONGAN        varchar(50) not null,
   primary key (ID_GOLONGAN)
) engine=InnoDB default charset=utf8mb4;

alter table golongan_obat comment 'Kategori obat';

/*==============================================================*/
/* Table: jadwal_praktik                                        */
/*==============================================================*/
create table jadwal_praktik
(
   ID_JADWAL            int not null auto_increment,
   ID_DOKTER            int not null,
   HARI                 varchar(15) not null,
   JAM_MULAI            time not null,
   JAM_SELESAI          time not null,
   primary key (ID_JADWAL)
) engine=InnoDB default charset=utf8mb4;

alter table jadwal_praktik comment 'Jadwal praktik dokter';

/*==============================================================*/
/* Table: kunjungan                                             */
/*==============================================================*/
create table kunjungan
(
   ID_KUNJUNGAN         int not null auto_increment,
   NO_RM                varchar(15) not null,
   ID_DOKTER            int not null,
   ID_ANTRIAN           int,
   TANGGAL_KUNJUNGAN    date not null,
   KELUHAN              text not null,
   DIAGNOSIS            text,
   JENIS_PEMBAYARAN     varchar(10) not null,
   STATUS_KUNJUNGAN     varchar(20) not null,
   primary key (ID_KUNJUNGAN)
) engine=InnoDB default charset=utf8mb4;

alter table kunjungan comment 'Transaksi kunjungan pasien (Umum atau BPJS)';

/*==============================================================*/
/* Table: log_aktivitas                                         */
/*==============================================================*/
create table log_aktivitas
(
   ID_LOG               bigint not null auto_increment,
   NAMA_TABEL           varchar(50) not null,
   JENIS_AKTIVITAS      varchar(10) not null,
   WAKTU                datetime not null,
   USER_PELAKU          varchar(100) not null,
   primary key (ID_LOG)
) engine=InnoDB default charset=utf8mb4;

alter table log_aktivitas comment 'Riwayat INSERT, UPDATE, DELETE';

/*==============================================================*/
/* Table: obat                                                  */
/*==============================================================*/
create table obat
(
   ID_OBAT              int not null auto_increment,
   ID_GOLONGAN          int not null,
   NAMA_OBAT            varchar(100) not null,
   SATUAN               varchar(20) not null,
   STOK                 int not null,
   HARGA                decimal(12,2) not null,
   primary key (ID_OBAT)
) engine=InnoDB default charset=utf8mb4;

alter table obat comment 'Data obat dan stok';

/*==============================================================*/
/* Table: pasien                                                */
/*==============================================================*/
create table pasien
(
   NO_RM                varchar(15) not null,
   NIK                  varchar(16) not null,
   NAMA_PASIEN          varchar(100) not null,
   JENIS_KELAMIN        char(1) not null,
   TANGGAL_LAHIR        date not null,
   GOLONGAN_DARAH       varchar(3),
   ALAMAT               varchar(255) not null,
   NO_BPJS              varchar(13),
   primary key (NO_RM),
   unique key AK_AK_NIK (NIK),
   unique key AK_AK_NO_BPJS (NO_BPJS)
) engine=InnoDB default charset=utf8mb4;

alter table pasien comment 'Data pasien dan nomor rekam medis';

/*==============================================================*/
/* Table: pembayaran                                            */
/*==============================================================*/
create table pembayaran
(
   ID_PEMBAYARAN        int not null auto_increment,
   ID_AKUN              int not null,
   ID_KUNJUNGAN         int,
   TANGGAL_BAYAR        date not null,
   BIAYA_PERIKSA        decimal(12,2) not null,
   BIAYA_OBAT           decimal(12,2) not null,
   TOTAL_BIAYA          decimal(12,2) not null,
   METODE_BAYAR         varchar(20) not null,
   STATUS_BAYAR         varchar(20) not null,
   primary key (ID_PEMBAYARAN)
) engine=InnoDB default charset=utf8mb4;

alter table pembayaran comment 'pembayaran di kasir (Umum atau BPJS)';

/*==============================================================*/
/* Table: poli                                                  */
/*==============================================================*/
create table poli
(
   ID_POLI              int not null auto_increment,
   NAMA_POLI            varchar(50) not null,
   primary key (ID_POLI)
) engine=InnoDB default charset=utf8mb4;

alter table poli comment 'Tiga poli klinik';

/*==============================================================*/
/* Table: resep                                                 */
/*==============================================================*/
create table resep
(
   ID_RESEP             int not null auto_increment,
   ID_KUNJUNGAN         int,
   TANGGAL_RESEP        date not null,
   STATUS_RESEP         varchar(20) not null,
   primary key (ID_RESEP)
) engine=InnoDB default charset=utf8mb4;

alter table resep comment 'resep dari kunjungan';

/*==============================================================*/
/* Table: resep_detail                                          */
/*==============================================================*/
create table resep_detail
(
   ID_RESEP_DETAIL      int not null auto_increment,
   ID_RESEP             int not null,
   ID_OBAT              int not null,
   JUMLAH               int not null,
   ATURAN_PAKAI         varchar(100) not null,
   primary key (ID_RESEP_DETAIL)
) engine=InnoDB default charset=utf8mb4;

alter table resep_detail comment 'Penghubung M:N resep dan obat';

/*==============================================================*/
/* Table: role                                                  */
/*==============================================================*/
create table role
(
   ID_ROLE              int not null auto_increment,
   NAMA_ROLE            varchar(50) not null,
   primary key (ID_ROLE)
) engine=InnoDB default charset=utf8mb4;

alter table role comment 'Peran pengguna sistem';

/*==============================================================*/
/* Table: telepon_pasien                                        */
/*==============================================================*/
create table telepon_pasien
(
   ID_TELEPON           int not null auto_increment,
   NO_RM                varchar(15) not null,
   NO_TELEPON           varchar(15) not null,
   KETERANGAN           varchar(30),
   primary key (ID_TELEPON)
) engine=InnoDB default charset=utf8mb4;

alter table telepon_pasien comment 'Nomor telepon pasien (atribut multivalue)';

alter table akun add constraint FK_MEMILIKI_ROLE foreign key (ID_ROLE)
      references role (ID_ROLE) on delete restrict on update cascade;

alter table antrian add constraint FK_MEMANGGIL_ANTRIAN foreign key (ID_AKUN)
      references akun (ID_AKUN) on delete restrict on update cascade;

alter table antrian add constraint FK_MENGAMBIL_ANTRIAN foreign key (NO_RM)
      references pasien (NO_RM) on delete restrict on update cascade;

alter table antrian add constraint FK_DITUJU_ANTRIAN foreign key (ID_POLI)
      references poli (ID_POLI) on delete restrict on update cascade;

alter table dokter add constraint FK_MEMILIKI_DOKTER foreign key (ID_POLI)
      references poli (ID_POLI) on delete restrict on update cascade;

alter table jadwal_praktik add constraint FK_MEMILIKI_JADWAL foreign key (ID_DOKTER)
      references dokter (ID_DOKTER) on delete restrict on update cascade;

alter table kunjungan add constraint FK_MELAKUKAN_KUNJUNGAN foreign key (NO_RM)
      references pasien (NO_RM) on delete restrict on update cascade;

alter table kunjungan add constraint FK_MEMERIKSA_KUNJUNGAN foreign key (ID_DOKTER)
      references dokter (ID_DOKTER) on delete restrict on update cascade;

alter table kunjungan add constraint FK_MEMILIKI_ANTRIAN foreign key (ID_ANTRIAN)
      references antrian (ID_ANTRIAN) on delete restrict on update cascade;

alter table obat add constraint FK_MENGELOMPOKKAN_OBAT foreign key (ID_GOLONGAN)
      references golongan_obat (ID_GOLONGAN) on delete restrict on update cascade;

alter table pembayaran add constraint FK_MEMPROSES_PEMBAYARAN foreign key (ID_AKUN)
      references akun (ID_AKUN) on delete restrict on update cascade;

alter table pembayaran add constraint FK_MELUNASI_KUNJUNGAN foreign key (ID_KUNJUNGAN)
      references kunjungan (ID_KUNJUNGAN) on delete restrict on update cascade;

alter table resep add constraint FK_DIGUNAKAN_PADA_KUNJUNGAN foreign key (ID_KUNJUNGAN)
      references kunjungan (ID_KUNJUNGAN) on delete restrict on update cascade;

alter table resep_detail add constraint FK_MEMILIKI_DETAIL_RESEP foreign key (ID_RESEP)
      references resep (ID_RESEP) on delete restrict on update cascade;

alter table resep_detail add constraint FK_DIRESEPKAN_DALAM foreign key (ID_OBAT)
      references obat (ID_OBAT) on delete restrict on update cascade;

alter table telepon_pasien add constraint FK_MEMILIKI_TELEPON foreign key (NO_RM)
      references pasien (NO_RM) on delete restrict on update cascade;

SET FOREIGN_KEY_CHECKS=1;
