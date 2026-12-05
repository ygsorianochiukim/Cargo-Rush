export interface Credentials {
  email: string;
  password: string;
}

export interface Me {
  name: string;
  email: string;
  role_label: string;
  company_name: string | null;
  permissions: string[];
}
